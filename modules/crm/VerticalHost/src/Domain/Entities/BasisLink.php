<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Typed basis-keyed link (`integration.aifina_basis_links_v2`) separating permanent basis `B`
 * (source identity) from Aifina's typed ULID document identifier (`doc_...`).
 *
 * Compatible with C42b (`urn:flexcrm:crm:aifina.commerce_invoice_draft.v2`):
 * `basisKeySha256 = SHA-256(JCS(basis))`.
 */
final readonly class BasisLink
{
    public const string TYPED_ULID_PATTERN = '/\A[a-z]{3,4}_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';
    public const string ORG_ULID_PATTERN = '/\Aorg_[0-9A-HJKMNP-TV-Z]{26}\z/';
    public const string RECEIPT_ULID_PATTERN = '/\A(?:rcp|cmd)_[0-9A-HJKMNP-TV-Z]{26}\z/';
    public const string HEX64_PATTERN = '/\A[0-9a-f]{64}\z/';
    public const string EXTERNAL_SYSTEM_PATTERN = '/\A[A-Z0-9_]{2,64}\z/';
    public const string SETTLEMENT_PART_PATTERN = '/\A[A-Za-z0-9._-]{1,64}\z/';

    public const array ALLOWED_ENVIRONMENTS = ['cloud', 'on_prem', 'staging', 'local'];

    public const array ALLOWED_STATES = [
        'ready',
        'in_flight',
        'unknown',
        'reconciled',
        'conflict',
        'isolated_zero_targets',
        'isolated_ambiguous_multiple',
    ];

    public const array ALLOWED_ORIGINS = ['v2_command', 'v2_event', 'legacy_backfill'];

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $installationId,
        public string $environment,
        public string $tenantOrgId,
        public string $externalSystem,
        public string $sourceKind,
        public string $sourceId,
        public string $targetKind,
        public string $settlementPartId,
        public string $basisKeySha256,
        public ?string $targetDocId,
        public ?string $legacyExternalEntityId,
        public ?string $cmdReceiptId,
        public ?int $snapshotRevision,
        public ?string $attemptKey,
        public ?string $bodyDigestSha256,
        public string $operationId,
        public string $linkState,
        public string $origin,
        public ?string $evidenceRef,
        public ?string $isolationReason,
        public ?string $ownerRole,
        public bool $legacyWriteFrozen,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
        if (trim($this->installationId) === '' || strlen($this->installationId) > 128) {
            self::invalid('vertical_host.invalid_installation_id', 'installationId must be 1..128 bytes.');
        }

        if (! in_array($this->environment, self::ALLOWED_ENVIRONMENTS, true)) {
            self::invalid('vertical_host.invalid_environment', sprintf('Unsupported environment "%s".', $this->environment));
        }

        if (preg_match(self::ORG_ULID_PATTERN, $this->tenantOrgId) !== 1) {
            self::invalid('vertical_host.invalid_tenant_org_id', sprintf('tenantOrgId "%s" must match org_<ULID>.', $this->tenantOrgId));
        }

        if (preg_match(self::EXTERNAL_SYSTEM_PATTERN, $this->externalSystem) !== 1) {
            self::invalid('vertical_host.invalid_external_system', sprintf('externalSystem "%s" is invalid.', $this->externalSystem));
        }

        if (trim($this->sourceKind) === '' || trim($this->sourceId) === '' || trim($this->targetKind) === '') {
            self::invalid('vertical_host.invalid_basis_identity', 'sourceKind, sourceId, and targetKind must be non-empty.');
        }

        if (preg_match(self::SETTLEMENT_PART_PATTERN, $this->settlementPartId) !== 1) {
            self::invalid('vertical_host.invalid_settlement_part', sprintf('settlementPartId "%s" is invalid.', $this->settlementPartId));
        }

        if (preg_match(self::HEX64_PATTERN, $this->basisKeySha256) !== 1) {
            self::invalid('vertical_host.invalid_basis_key', 'basisKeySha256 must be a lowercase 64-hex SHA-256 digest.');
        }

        if ($this->targetDocId !== null && preg_match(self::TYPED_ULID_PATTERN, $this->targetDocId) !== 1) {
            self::invalid('vertical_host.invalid_target_doc_id', sprintf('targetDocId "%s" must match typed ULID syntax.', $this->targetDocId));
        }

        if ($this->cmdReceiptId !== null && preg_match(self::RECEIPT_ULID_PATTERN, $this->cmdReceiptId) !== 1) {
            self::invalid('vertical_host.invalid_cmd_receipt_id', sprintf('cmdReceiptId "%s" must match rcp_/cmd_ ULID syntax.', $this->cmdReceiptId));
        }

        if ($this->snapshotRevision !== null && $this->snapshotRevision < 1) {
            self::invalid('vertical_host.invalid_snapshot_revision', 'snapshotRevision must be >= 1.');
        }

        if ($this->attemptKey !== null && preg_match(self::HEX64_PATTERN, $this->attemptKey) !== 1) {
            self::invalid('vertical_host.invalid_attempt_key', 'attemptKey must be a lowercase 64-hex SHA-256 digest.');
        }

        if ($this->bodyDigestSha256 !== null && preg_match(self::HEX64_PATTERN, $this->bodyDigestSha256) !== 1) {
            self::invalid('vertical_host.invalid_body_digest', 'bodyDigestSha256 must be a lowercase 64-hex SHA-256 digest.');
        }

        if (! in_array($this->linkState, self::ALLOWED_STATES, true)) {
            self::invalid('vertical_host.invalid_basis_link_state', sprintf('Unsupported linkState "%s".', $this->linkState));
        }

        if (! in_array($this->origin, self::ALLOWED_ORIGINS, true)) {
            self::invalid('vertical_host.invalid_basis_link_origin', sprintf('Unsupported origin "%s".', $this->origin));
        }

        if ($this->linkState === 'reconciled' && $this->targetDocId === null) {
            self::invalid('vertical_host.reconciled_missing_target', 'reconciled basis link requires non-null targetDocId.');
        }

        if (
            in_array($this->linkState, ['isolated_zero_targets', 'isolated_ambiguous_multiple', 'conflict'], true)
            && ($this->isolationReason === null || trim($this->isolationReason) === '' || $this->ownerRole === null || trim($this->ownerRole) === '')
        ) {
            self::invalid('vertical_host.isolated_missing_metadata', 'Isolated or conflicted basis link requires isolationReason and ownerRole.');
        }

        if (
            $this->origin === 'legacy_backfill'
            && $this->linkState === 'reconciled'
            && ($this->evidenceRef === null || trim($this->evidenceRef) === '')
        ) {
            self::invalid('vertical_host.legacy_backfill_unverified', 'legacy_backfill basis link cannot be reconciled without evidenceRef.');
        }
    }

    /**
     * Computes `basisKeySha256 = SHA-256(JCS(basis))` per C42b (`commerce-invoice-draft.v2`).
     */
    #[\NoDiscard]
    public static function computeBasisKeySha256(
        string $installationId,
        string $environment,
        string $accountId,
        string $companyId,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceKind,
        string $sourceId,
        string $targetKind,
        string $settlementPartId,
        JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ): string {
        $basis = [
            'accountId' => $accountId,
            'companyId' => $companyId,
            'environment' => $environment,
            'externalSystem' => $externalSystem,
            'installationId' => $installationId,
            'settlementPartId' => $settlementPartId,
            'sourceId' => $sourceId,
            'sourceKind' => $sourceKind,
            'targetKind' => $targetKind,
            'tenantOrgId' => $tenantOrgId,
        ];

        return hash('sha256', $canonicalizer->canonicalizeValue($basis, true));
    }

    #[\NoDiscard]
    public function sourceEntityRef(): string
    {
        return $this->sourceKind.':'.$this->sourceId;
    }

    private static function invalid(string $code, string $detail): never
    {
        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 422,
        );
    }
}
