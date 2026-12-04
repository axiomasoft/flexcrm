<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Releases an active LegalHold (`files.legal_hold.release`, MCP `files_release_legal_hold`)
 * with AlwaysTwoPhase HITL, 4-eyes SoD (`actor !== placed_by_user_id`), `dual_control_approver_id`,
 * minimum 20-char reason, and 24h RFC 8785 JCS idempotency.
 */
#[Operation(
    id: 'files.legal_hold.release',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Release an active legal hold with 4-eyes SoD and HITL confirmation.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/legal-holds/{holdId}/release')]
#[ExposeWire(
    path: '/internal/v1/files/legal-holds/release',
    allowedCallers: ['central', 'crm', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_release_legal_hold',
    description: 'Release an active legal hold with mandatory 4-eyes separation of duties and HITL confirmation.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('files.legal_hold.release')]
#[RequiresEntitlement(featureKey: 'compliance.legal_hold.enabled', appSlot: 'plan:base')]
final readonly class ReleaseLegalHoldAction
{
    public const int MIN_REASON_LENGTH = 20;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string AT1_PATTERN = '/\Aat1:[A-Za-z0-9_.-]{8,256}\z/';

    /**
     * @param ?Closure(OperationContext, string, string, string): bool $confirmationVerifier
     */
    public function __construct(
        private LegalHoldRepository $holds,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private ?Closure $confirmationVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        ReleaseLegalHoldInput $input,
        OperationContext $ctx,
        ?DateTimeImmutable $now = null,
    ): ReleaseLegalHoldOutput {
        // S11 fail-closed: capability/AppSeat comes strictly from verified OperationContext
        if (! $ctx->hasLicensedAppSlot('app:compliance')
            && ! $ctx->hasLicensedAppSlot('addon:compliance_archive')
            && ! $ctx->hasLicensedAppSlot('plan:base')) {
            throw DocumentVaultProblems::fromCode(
                'insufficient_capability',
                403,
                detail: 'Compliance AppSeat or base legal_hold slot is required.',
            );
        }

        if ($input->confirmationToken === null || preg_match(self::AT1_PATTERN, $input->confirmationToken) !== 1) {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'AlwaysTwoPhase human confirmation gate (explicit at1: ticket) is required to release a legal hold.',
            );
        }

        if (preg_match(self::UUID_PATTERN, $input->holdId) !== 1
            || preg_match(self::UUID_PATTERN, $input->dualControlApproverId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid holdId and dualControlApproverId UUIDs are required.');
        }

        $reason = trim($input->releaseReason);
        if (iconv_strlen($reason, 'UTF-8') < self::MIN_REASON_LENGTH) {
            throw DocumentVaultProblems::fromCode(
                'validation_failed',
                422,
                detail: sprintf('Release reason must be at least %d characters.', self::MIN_REASON_LENGTH),
            );
        }

        if (strcasecmp($input->dualControlApproverId, $ctx->actorUserId->value) === 0) {
            throw DocumentVaultProblems::fromCode(
                'sod_violation',
                403,
                detail: 'Dual-control approver must be distinct from the releasing actor.',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $referenceNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'account_id' => strtolower($ctx->accountId->value),
            'hold_id' => strtolower($input->holdId),
            'dual_control_approver_id' => strtolower($input->dualControlApproverId),
            'release_reason' => $reason,
        ]))->value;

        $repoConfirmationToken = null;
        if ($this->confirmationVerifier !== null) {
            if (($this->confirmationVerifier)($ctx, 'files.legal_hold.release', $jcsDigest, $input->confirmationToken) !== true) {
                throw DocumentVaultProblems::fromCode(
                    'confirmation_required',
                    428,
                    detail: 'Confirmation ticket signature verification failed.',
                );
            }
        } else {
            $repoConfirmationToken = $input->confirmationToken;
        }

        $idempotencyKey = $ctx->idempotencyKey ?? 'jcs24h:'.$jcsDigest;

        $released = $this->holds->releaseHold(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            holdId: strtolower($input->holdId),
            releasedByUserId: $ctx->actorUserId->value,
            dualControlApproverId: strtolower($input->dualControlApproverId),
            releaseReason: $reason,
            idempotencyKey: $idempotencyKey,
            jcsDigest: $jcsDigest,
            now: $referenceNow,
            activeRoleId: $ctx->activeRoleId?->value,
            traceparent: $ctx->traceparent,
            confirmationToken: $repoConfirmationToken,
        );

        return new ReleaseLegalHoldOutput(
            legalHoldId: (string) $released['id'],
            status: (string) ($released['status'] ?? 'released'),
            releasedAtIso: isset($released['released_at']) ? (string) $released['released_at'] : $referenceNow->format(DATE_ATOM),
            jcsDigest: $jcsDigest,
            outboxEvent: 'files.legal_hold.released.v1',
        );
    }
}

final readonly class ReleaseLegalHoldInput
{
    public function __construct(
        public string $holdId,
        public string $dualControlApproverId,
        public string $releaseReason,
        public ?string $confirmationToken = null,
    ) {}
}

final readonly class ReleaseLegalHoldOutput
{
    public function __construct(
        public string $legalHoldId,
        public string $status,
        public string $releasedAtIso,
        public string $jcsDigest,
        public string $outboxEvent,
    ) {}
}
