<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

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
    private const string AT1_PATTERN = '/\Aat1:[A-Za-z0-9_.-]{4,124}\z/';

    public function __construct(
        private LegalHoldRepository $holds,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(ReleaseLegalHoldInput $input, OperationContext $ctx): ReleaseLegalHoldOutput
    {
        if (! self::hasValidConfirmation($ctx, $input->confirmationToken)) {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'AlwaysTwoPhase human confirmation gate (at1: ticket) is required to release a legal hold.',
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
        $existing = $this->holds->findHoldById($ctx->accountId->value, $companyId, $input->holdId);
        if ($existing === null) {
            throw DocumentVaultProblems::fromCode('legal_hold_not_found', 404, detail: 'Legal hold not found.');
        }

        if (strcasecmp((string) $existing['placed_by_user_id'], $ctx->actorUserId->value) === 0) {
            throw DocumentVaultProblems::fromCode(
                'sod_violation',
                403,
                detail: '4-eyes SoD violation: actor cannot release a legal hold they placed.',
            );
        }

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'account_id' => strtolower($ctx->accountId->value),
            'hold_id' => strtolower($input->holdId),
            'dual_control_approver_id' => strtolower($input->dualControlApproverId),
            'release_reason' => $reason,
        ]))->value;

        $released = $this->holds->releaseHold(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            holdId: strtolower($input->holdId),
            releasedByUserId: $ctx->actorUserId->value,
            dualControlApproverId: strtolower($input->dualControlApproverId),
            releaseReason: $reason,
        );

        return new ReleaseLegalHoldOutput(
            legalHoldId: (string) $released['id'],
            status: (string) ($released['status'] ?? 'released'),
            releasedAtIso: isset($released['released_at']) ? (string) $released['released_at'] : gmdate(DATE_ATOM),
            jcsDigest: $jcsDigest,
            outboxEvent: 'files.legal_hold.released.v1',
        );
    }

    private static function hasValidConfirmation(OperationContext $ctx, ?string $token): bool
    {
        if ($ctx->idempotencyKey !== null && preg_match(self::AT1_PATTERN, $ctx->idempotencyKey) === 1) {
            return true;
        }

        return $token !== null && preg_match(self::AT1_PATTERN, $token) === 1;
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
