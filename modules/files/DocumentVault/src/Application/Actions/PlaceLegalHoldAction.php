<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use DateTimeImmutable;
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
use Throwable;

/**
 * Places a statutory 402-FZ or litigation LegalHold (`Wire #8`, `files.legal_hold.place`,
 * MCP `files_place_legal_hold`) with AlwaysTwoPhase HITL and 7d RFC 8785 JCS idempotency.
 */
#[Operation(
    id: 'files.legal_hold.place',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_7D,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Place a statutory 402-FZ or litigation legal hold with mandatory HITL confirmation.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/legal-holds')]
#[ExposeWire(
    path: '/internal/v1/files/legal-holds/place',
    allowedCallers: ['central', 'crm', 'files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_place_legal_hold',
    description: 'Place a statutory 402-FZ or litigation legal hold on a node, folder subtree, or entity drive.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('files.legal_hold.place')]
#[RequiresEntitlement(featureKey: 'compliance.legal_hold.enabled', appSlot: 'plan:base')]
final readonly class PlaceLegalHoldAction
{
    public const int MIN_REASON_LENGTH = 15;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string AT1_PATTERN = '/\Aat1:[A-Za-z0-9_.-]{4,124}\z/';

    /** @var list<string> */
    public const array SCOPE_TYPES = ['node', 'folder_subtree', 'entity_drive'];

    /** @var list<string> */
    public const array HOLD_CATEGORIES = [
        '402fz_accounting_primary',
        'litigation',
        'tax_audit',
        'regulatory_investigation',
    ];

    public function __construct(
        private LegalHoldRepository $holds,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(
        PlaceLegalHoldInput $input,
        OperationContext $ctx,
        ?DateTimeImmutable $now = null,
    ): PlaceLegalHoldOutput {
        if (! $input->hasComplianceCapability) {
            throw DocumentVaultProblems::fromCode(
                'insufficient_capability',
                403,
                detail: 'Compliance legal_hold capability is required.',
            );
        }

        if ($ctx->licensedAppSlots !== []
            && ! $ctx->hasLicensedAppSlot('app:compliance')
            && ! $ctx->hasLicensedAppSlot('addon:compliance_archive')
            && ! $ctx->hasLicensedAppSlot('plan:base')) {
            throw DocumentVaultProblems::fromCode(
                'insufficient_capability',
                403,
                detail: 'Compliance AppSeat or base legal_hold slot is required.',
            );
        }

        if ($ctx->channel !== 'in_process' && ! self::hasValidConfirmation($ctx, $input->confirmationToken)) {
            throw DocumentVaultProblems::fromCode(
                'confirmation_required',
                428,
                detail: 'AlwaysTwoPhase human confirmation gate (at1: ticket) is required to place a legal hold.',
            );
        }

        if (! in_array($input->scopeType, self::SCOPE_TYPES, true)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Unsupported legal hold scopeType.');
        }

        if (preg_match(self::UUID_PATTERN, $input->scopeId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid scopeId UUID is required.');
        }

        if (! in_array($input->holdCategory, self::HOLD_CATEGORIES, true)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Unsupported holdCategory.');
        }

        if (trim($input->legalBasisCode) === '') {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'legalBasisCode is required.');
        }

        $reason = trim($input->reason);
        if (iconv_strlen($reason, 'UTF-8') < self::MIN_REASON_LENGTH) {
            throw DocumentVaultProblems::fromCode(
                'validation_failed',
                422,
                detail: sprintf('Legal hold reason must be at least %d characters.', self::MIN_REASON_LENGTH),
            );
        }

        $referenceNow = $now ?? new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $retainUntil = $this->resolveAndValidateRetention($input, $referenceNow);

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'account_id' => strtolower($ctx->accountId->value),
            'scope_type' => $input->scopeType,
            'scope_id' => strtolower($input->scopeId),
            'hold_category' => $input->holdCategory,
            'external_ref' => $input->externalRef,
        ]))->value;

        $placed = $this->holds->placeHold(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            scopeType: $input->scopeType,
            scopeId: strtolower($input->scopeId),
            holdCategory: $input->holdCategory,
            legalBasisCode: trim($input->legalBasisCode),
            reason: $reason,
            placedByUserId: $ctx->actorUserId->value,
            retainUntil: $retainUntil,
            externalRef: $input->externalRef,
        );

        return new PlaceLegalHoldOutput(
            legalHoldId: (string) $placed['id'],
            status: (string) ($placed['status'] ?? 'active'),
            holdCategory: $input->holdCategory,
            retainUntilIso: $retainUntil?->format(DATE_ATOM),
            jcsDigest: $jcsDigest,
            outboxEvent: 'files.legal_hold.placed.v1',
        );
    }

    private function resolveAndValidateRetention(PlaceLegalHoldInput $input, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $retainUntil = null;
        if ($input->retainUntilIso !== null && trim($input->retainUntilIso) !== '') {
            try {
                $retainUntil = new DateTimeImmutable($input->retainUntilIso);
            } catch (Throwable) {
                throw DocumentVaultProblems::fromCode('invalid_retention_period', 422, detail: 'Invalid retainUntilIso date-time.');
            }
            if ($retainUntil <= $now) {
                throw DocumentVaultProblems::fromCode('invalid_retention_period', 422, detail: 'retainUntil must be in the future.');
            }
        }

        if ($input->holdCategory === '402fz_accounting_primary') {
            $minYears = $input->isPledgeContract ? 10 : 5;
            if ($input->retentionYears !== null && $input->retentionYears < $minYears) {
                throw DocumentVaultProblems::fromCode(
                    'invalid_retention_period',
                    422,
                    detail: sprintf('402-FZ primary accounting documents require at least %d years retention.', $minYears),
                );
            }
            $minUntil = $now->modify(sprintf('+%d years', $minYears));
            if ($retainUntil === null) {
                $retainUntil = $now->modify(sprintf('+%d years', $input->retentionYears ?? $minYears));
            } elseif ($retainUntil < $minUntil) {
                throw DocumentVaultProblems::fromCode(
                    'invalid_retention_period',
                    422,
                    detail: sprintf('402-FZ retainUntil cannot be earlier than +%d years.', $minYears),
                );
            }
        }

        return $retainUntil;
    }

    private static function hasValidConfirmation(OperationContext $ctx, ?string $token): bool
    {
        if ($ctx->idempotencyKey !== null && preg_match(self::AT1_PATTERN, $ctx->idempotencyKey) === 1) {
            return true;
        }

        return $token !== null && preg_match(self::AT1_PATTERN, $token) === 1;
    }
}

final readonly class PlaceLegalHoldInput
{
    public function __construct(
        public string $scopeType,
        public string $scopeId,
        public string $holdCategory,
        public string $legalBasisCode,
        public string $reason,
        public ?string $retainUntilIso = null,
        public ?int $retentionYears = null,
        public bool $isPledgeContract = false,
        public ?string $externalRef = null,
        public ?string $confirmationToken = null,
        public bool $hasComplianceCapability = true,
    ) {}
}

final readonly class PlaceLegalHoldOutput
{
    public function __construct(
        public string $legalHoldId,
        public string $status,
        public string $holdCategory,
        public ?string $retainUntilIso,
        public string $jcsDigest,
        public string $outboxEvent,
    ) {}
}
