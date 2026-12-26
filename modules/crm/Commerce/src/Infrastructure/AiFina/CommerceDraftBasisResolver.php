<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Resolves and verifies permanent basis `B`, attempt key `k_r`, and JCS snapshot digest `h_r`
 * strictly from authoritative Commerce snapshots (`C44a`, `Z287`, `Z291`, `S02`, `S11`, zero imports into `VerticalHost`).
 */
final readonly class CommerceDraftBasisResolver
{
    private const string HEX64_PATTERN = '/\A[0-9a-f]{64}\z/';
    private const string ORG_ULID_PATTERN = '/\Aorg_[0-9A-HJKMNP-TV-Z]{26}\z/';
    private const string EXTERNAL_SYSTEM_PATTERN = '/\A[A-Z0-9_]{2,64}\z/';
    private const array ALLOWED_ENVIRONMENTS = ['cloud', 'on_prem', 'staging', 'local'];

    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Loads and validates an exact revision snapshot for display/confirmation preparation.
     * Refuses missing revisions (never selects latest), missing/mismatched dealId, unapproved UPD_503,
     * unspecified/mismatched leaderMode, or event leaderMode without delegationRef.
     */
    #[\NoDiscard]
    public function resolveExactRevision(
        AuthoritativeInvoiceSnapshotSource $source,
        string $accountId,
        string $companyId,
        ?string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        ?string $expectedLeaderMode = null,
        string $targetKind = 'commercial_invoice_draft',
    ): ResolvedDraftBasis {
        $this->validateBasisEnvelopeParams(
            $accountId,
            $companyId,
            $dealId,
            $installationId,
            $environment,
            $tenantOrgId,
            $externalSystem,
            $sourceInvoiceId,
            $settlementPartId,
            $requestedRevision,
            $operationId,
            $targetKind,
        );

        $snapshot = $source->findExactRevision(
            accountId: $accountId,
            companyId: $companyId,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            revision: $requestedRevision,
        );

        if ($snapshot === null) {
            $available = $source->listAvailableRevisions($accountId, $companyId, $sourceInvoiceId, $settlementPartId);
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.snapshot_revision_missing',
                detail: sprintf(
                    'Authoritative snapshot for invoice "%s" part "%s" revision %d is missing; selecting another revision is forbidden.',
                    $sourceInvoiceId,
                    $settlementPartId,
                    $requestedRevision,
                ),
                context: [
                    'source_invoice_id' => $sourceInvoiceId,
                    'settlement_part_id' => $settlementPartId,
                    'requested_revision' => $requestedRevision,
                    'available_revisions' => $available,
                ],
                httpStatusOverride: 422,
            );
        }

        return $this->buildFromSnapshot(
            snapshot: $snapshot,
            accountId: $accountId,
            companyId: $companyId,
            dealId: (string) $dealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $requestedRevision,
            operationId: $operationId,
            expectedLeaderMode: $expectedLeaderMode,
            targetKind: $targetKind,
        );
    }

    /**
     * Re-verifies the authoritative Commerce snapshot at confirmation time.
     * - Rejects tampered `presentedBasisKeySha256` (e.g. key copied from existing invoice `b`).
     * - Rejects tampered `presentedAttemptKey`.
     * - Rejects changed line items/totals between display and confirmation (`expectedBodyDigestSha256 !== h_r`) with 409.
     * - Enforces Z291 conflicts against an already-recorded attempt/revision on the same basis `B`.
     * Returns ONLY the freshly verified authoritative snapshot.
     */
    #[\NoDiscard]
    public function confirmSnapshot(
        AuthoritativeInvoiceSnapshotSource $source,
        string $accountId,
        string $companyId,
        ?string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        string $expectedBodyDigestSha256,
        ?string $expectedLeaderMode = null,
        ?string $presentedBasisKeySha256 = null,
        ?string $presentedAttemptKey = null,
        ?string $existingAttemptKey = null,
        ?string $existingBodyDigestSha256 = null,
        ?int $existingSnapshotRevision = null,
        string $targetKind = 'commercial_invoice_draft',
    ): ResolvedDraftBasis {
        if (preg_match(self::HEX64_PATTERN, $expectedBodyDigestSha256) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_expected_digest',
                detail: 'Confirmation requires a lowercase 64-hex expectedBodyDigestSha256 (h_r).',
                httpStatusOverride: 422,
            );
        }

        $resolved = $this->resolveExactRevision(
            source: $source,
            accountId: $accountId,
            companyId: $companyId,
            dealId: $dealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $requestedRevision,
            operationId: $operationId,
            expectedLeaderMode: $expectedLeaderMode,
            targetKind: $targetKind,
        );

        // Reject substituted basis key (e.g. forged key copied from existing invoice b)
        if ($presentedBasisKeySha256 !== null && ! hash_equals($resolved->basisKeySha256, $presentedBasisKeySha256)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.basis_key_mismatch',
                detail: 'Presented basisKeySha256 does not match the authoritative basis B for this invoice and settlement part.',
                context: [
                    'expected_basis_key' => $resolved->basisKeySha256,
                    'presented_basis_key' => $presentedBasisKeySha256,
                ],
                httpStatusOverride: 409,
            );
        }

        // Reject substituted attempt key
        if ($presentedAttemptKey !== null && ! hash_equals($resolved->attemptKey, $presentedAttemptKey)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.attempt_key_mismatch',
                detail: 'Presented attemptKey does not match the authoritative attempt key k_r for this basis and revision.',
                context: [
                    'expected_attempt_key' => $resolved->attemptKey,
                    'presented_attempt_key' => $presentedAttemptKey,
                ],
                httpStatusOverride: 409,
            );
        }

        // Reject line/total drift between display and confirmation
        if (! hash_equals($resolved->bodyDigestSha256, $expectedBodyDigestSha256)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.snapshot_digest_mismatch',
                detail: 'Authoritative snapshot changed since display; re-comparison of h_r is required before confirmation.',
                context: [
                    'expected_body_digest_sha256' => $expectedBodyDigestSha256,
                    'authoritative_body_digest_sha256' => $resolved->bodyDigestSha256,
                    'snapshot_revision' => $resolved->snapshotRevision,
                    'requires_recomparison' => true,
                ],
                httpStatusOverride: 409,
            );
        }

        // Z291: same attempt key k4 with a different body digest h4 -> hard conflict
        if (
            $existingAttemptKey !== null
            && $existingBodyDigestSha256 !== null
            && hash_equals($existingAttemptKey, $resolved->attemptKey)
            && ! hash_equals($existingBodyDigestSha256, $resolved->bodyDigestSha256)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.attempt_payload_conflict',
                detail: 'Attempt key k_r already exists with a different bodyDigestSha256 (h_r); overwrite is forbidden.',
                context: [
                    'attempt_key' => $resolved->attemptKey,
                    'existing_body_digest_sha256' => $existingBodyDigestSha256,
                    'requested_body_digest_sha256' => $resolved->bodyDigestSha256,
                ],
                httpStatusOverride: 409,
            );
        }

        // Z291: different revision (e.g. rev 5) on an already-occupied basis B requires author comparison
        if (
            $existingSnapshotRevision !== null
            && $existingSnapshotRevision !== $resolved->snapshotRevision
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.basis_revision_requires_comparison',
                detail: sprintf(
                    'Basis B is already occupied by revision %d; revision %d requires explicit comparison and author decision.',
                    $existingSnapshotRevision,
                    $resolved->snapshotRevision,
                ),
                context: [
                    'basis_key_sha256' => $resolved->basisKeySha256,
                    'existing_snapshot_revision' => $existingSnapshotRevision,
                    'requested_snapshot_revision' => $resolved->snapshotRevision,
                    'requires_recomparison' => true,
                ],
                httpStatusOverride: 409,
            );
        }

        return $resolved;
    }

    /**
     * Computes `ResolvedDraftBasis` strictly from an already-loaded `AuthoritativeInvoiceSnapshot`.
     */
    #[\NoDiscard]
    public function buildFromSnapshot(
        AuthoritativeInvoiceSnapshot $snapshot,
        string $accountId,
        string $companyId,
        string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        ?string $expectedLeaderMode = null,
        string $targetKind = 'commercial_invoice_draft',
    ): ResolvedDraftBasis {
        if ($targetKind !== 'commercial_invoice_draft' || $snapshot->targetKind !== 'commercial_invoice_draft') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.unapproved_target_kind',
                detail: 'Only targetKind "commercial_invoice_draft" is allowed; UPD_503 substitution is forbidden.',
                httpStatusOverride: 422,
            );
        }

        if (! hash_equals($accountId, $snapshot->accountId) || ! hash_equals($companyId, $snapshot->companyId)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'commerce.snapshot_scope_mismatch',
                detail: 'Snapshot account/company does not match the active company scope.',
                httpStatusOverride: 403,
            );
        }

        if ($snapshot->dealId === null || ! hash_equals($dealId, $snapshot->dealId)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.snapshot_deal_mismatch',
                detail: 'Snapshot dealId does not match the requested deal D.',
                httpStatusOverride: 422,
            );
        }

        if (
            ! hash_equals($sourceInvoiceId, $snapshot->sourceInvoiceId)
            || ! hash_equals($settlementPartId, $snapshot->settlementPartId)
            || $requestedRevision !== $snapshot->snapshotRevision
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.snapshot_identity_mismatch',
                detail: 'Loaded snapshot does not match requested sourceInvoiceId, settlementPartId, or revision.',
                httpStatusOverride: 422,
            );
        }

        $leaderMode = $snapshot->leaderMode;
        if ($leaderMode !== 'command' && $leaderMode !== 'event') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'commerce.leader_mode_unspecified',
                detail: 'Snapshot leaderMode ("command" or "event") must be explicitly fixed before draft resolution.',
                httpStatusOverride: 403,
            );
        }
        if ($expectedLeaderMode !== null && $expectedLeaderMode !== $leaderMode) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.leader_mode_mismatch',
                detail: sprintf('Requested leaderMode "%s" conflicts with snapshot leaderMode "%s".', $expectedLeaderMode, $leaderMode),
                httpStatusOverride: 409,
            );
        }

        $delegationRef = $snapshot->delegationRef !== null ? trim($snapshot->delegationRef) : null;
        if ($delegationRef === '') {
            $delegationRef = null;
        }
        if ($leaderMode === 'event' && $delegationRef === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'commerce.event_delegation_required',
                detail: 'Event leaderMode requires an explicit non-empty delegationRef before reserving operationId.',
                httpStatusOverride: 403,
            );
        }

        $basis = [
            'accountId' => $accountId,
            'companyId' => $companyId,
            'environment' => $environment,
            'externalSystem' => $externalSystem,
            'installationId' => $installationId,
            'settlementPartId' => $settlementPartId,
            'sourceId' => $sourceInvoiceId,
            'sourceKind' => $snapshot->sourceKind,
            'targetKind' => $targetKind,
            'tenantOrgId' => $tenantOrgId,
        ];
        $basisKeySha256 = hash('sha256', $this->canonicalizer->canonicalizeValue($basis, true));

        $document = $snapshot->toV2DocumentArray();
        $bodyDigestSha256 = hash('sha256', $this->canonicalizer->canonicalizeValue($document, true));

        $attemptKeyInput = [
            'basisKeySha256' => $basisKeySha256,
            'operation' => ResolvedDraftBasis::OPERATION_CREATE_DRAFT,
            'snapshotRevision' => $snapshot->snapshotRevision,
        ];
        $attemptKey = hash('sha256', $this->canonicalizer->canonicalizeValue($attemptKeyInput, true));

        $attempt = [
            'attemptKey' => $attemptKey,
            'bodyDigestSha256' => $bodyDigestSha256,
            'delegationRef' => $delegationRef,
            'leaderMode' => $leaderMode,
            'operation' => ResolvedDraftBasis::OPERATION_CREATE_DRAFT,
            'operationId' => $operationId,
            'snapshotRevision' => $snapshot->snapshotRevision,
        ];

        return new ResolvedDraftBasis(
            basis: $basis,
            basisKeySha256: $basisKeySha256,
            attempt: $attempt,
            attemptKey: $attemptKey,
            operationId: $operationId,
            snapshotRevision: $snapshot->snapshotRevision,
            leaderMode: $leaderMode,
            delegationRef: $delegationRef,
            bodyDigestSha256: $bodyDigestSha256,
            document: $document,
            dealId: $snapshot->dealId,
            sourceInvoiceId: $snapshot->sourceInvoiceId,
            settlementPartId: $snapshot->settlementPartId,
        );
    }

    private function validateBasisEnvelopeParams(
        string $accountId,
        string $companyId,
        ?string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        string $targetKind,
    ): void {
        if ($targetKind !== 'commercial_invoice_draft') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.unapproved_target_kind',
                detail: 'Only targetKind "commercial_invoice_draft" is allowed; UPD_503 substitution is forbidden.',
                httpStatusOverride: 422,
            );
        }
        if (
            preg_match(AuthoritativeInvoiceSnapshot::UUID_V7_PATTERN, $accountId) !== 1
            || preg_match(AuthoritativeInvoiceSnapshot::UUID_V7_PATTERN, $companyId) !== 1
            || preg_match(AuthoritativeInvoiceSnapshot::UUID_V7_PATTERN, $sourceInvoiceId) !== 1
            || preg_match(AuthoritativeInvoiceSnapshot::UUID_V7_PATTERN, $operationId) !== 1
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_basis_params',
                detail: 'accountId, companyId, sourceInvoiceId, and operationId must be valid UUIDv7.',
                httpStatusOverride: 422,
            );
        }
        if ($dealId === null || preg_match(AuthoritativeInvoiceSnapshot::UUID_V7_PATTERN, $dealId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.snapshot_deal_missing',
                detail: 'Non-null UUIDv7 dealId D is required to resolve invoice draft basis.',
                httpStatusOverride: 422,
            );
        }
        if (trim($installationId) === '' || strlen($installationId) > 128) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_basis_params',
                detail: 'installationId must be 1..128 bytes.',
                httpStatusOverride: 422,
            );
        }
        if (! in_array($environment, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_basis_params',
                detail: sprintf('Unsupported environment "%s".', $environment),
                httpStatusOverride: 422,
            );
        }
        if (preg_match(self::ORG_ULID_PATTERN, $tenantOrgId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_basis_params',
                detail: 'tenantOrgId must match org_<ULID>.',
                httpStatusOverride: 422,
            );
        }
        if (preg_match(self::EXTERNAL_SYSTEM_PATTERN, $externalSystem) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_basis_params',
                detail: 'externalSystem must match ^[A-Z0-9_]{2,64}$.',
                httpStatusOverride: 422,
            );
        }
        if (preg_match(AuthoritativeInvoiceSnapshot::SETTLEMENT_PART_PATTERN, $settlementPartId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_settlement_part',
                detail: 'settlementPartId must match ^[A-Za-z0-9._-]{1,64}$.',
                httpStatusOverride: 422,
            );
        }
        if ($requestedRevision < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_snapshot_revision',
                detail: 'requestedRevision must be >= 1.',
                httpStatusOverride: 422,
            );
        }
    }
}
