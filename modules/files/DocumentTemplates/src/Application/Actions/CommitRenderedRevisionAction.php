<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Wire #4 (`files.revisions.commit_rendered`): commits a malware-scanned rendered revision
 * in one short PostgreSQL transaction (`<= 6 ms`) after verifying `ApprovedCommandContextResolver`
 * and `LegalHold` (`423 blocked_by_legal_hold`, `422 blob_not_clean`, `409 occ_conflict`).
 *
 * Replaces legacy `'comms'` target cell with canonical `['crm', 'messenger', 'feed']` (`ADR-N07`).
 */
#[Operation(
    id: 'files.revisions.commit_rendered',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Commit a clean rendered document revision to a Vault node in one short PG transaction.',
)]
#[ExposeWire(
    path: '/internal/v1/files/revisions/commit-rendered',
    allowedCallers: ['files', 'messenger', 'feed', 'crm'],
    mutation: true,
)]
#[RequiresPermission('wire.files.commit_rendered')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class CommitRenderedRevisionAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string SHA256_PATTERN = '/\A[0-9a-f]{64}\z/i';

    /** @var list<string> */
    public const array OUTBOX_TARGET_CELLS = ['crm', 'messenger', 'feed'];

    /**
     * @param ?Closure(string, ?string, OperationContext): bool $approvedContextChecker
     * @param ?Closure(string, string, string, string): bool $legalHoldChecker
     * @param ?Closure(string, string, string): ?array<string, mixed> $blobLoader
     * @param ?Closure(array<string, mixed>, OperationContext): array<string, mixed> $revisionCommitter
     */
    public function __construct(
        private ?Closure $approvedContextChecker = null,
        private ?Closure $legalHoldChecker = null,
        private ?Closure $blobLoader = null,
        private ?Closure $revisionCommitter = null,
    ) {}

    #[\NoDiscard]
    public function execute(CommitRenderedRevisionInput $input, OperationContext $ctx): CommitRenderedRevisionOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->renderJobId) !== 1
            || preg_match(self::UUID_PATTERN, $input->targetNodeId) !== 1
            || preg_match(self::UUID_PATTERN, $input->blobId) !== 1) {
            throw DocumentTemplatesProblems::fromCode('validation_failed', 422, 'Valid renderJobId, targetNodeId, and blobId UUIDs are required.');
        }

        if ($input->expectedSha256 !== null && preg_match(self::SHA256_PATTERN, $input->expectedSha256) !== 1) {
            throw DocumentTemplatesProblems::fromCode('validation_failed', 422, 'expectedSha256 must be a 64-char hex digest.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentTemplatesProblems::fromCode('scope_required', 403);
        $accountId = $ctx->accountId->value;

        if ($this->approvedContextChecker !== null && ! ($this->approvedContextChecker)($accountId, $input->approvedProposalId, $ctx)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'files.approved_context_mismatch',
                detail: 'ApprovedCommandContextResolver rejected tenant/proposal context binding.',
            );
        }

        if ($this->legalHoldChecker !== null && ($this->legalHoldChecker)($accountId, $companyId, $input->targetNodeId, $input->targetDriveId)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'files.blocked_by_legal_hold',
                detail: 'Target node or drive is under an active statutory LegalHold.',
                httpStatusOverride: 423,
                legacyCode: 'blocked_by_legal_hold',
            );
        }

        $blobMeta = $this->blobLoader !== null ? ($this->blobLoader)($accountId, $companyId, $input->blobId) : null;
        if ($this->blobLoader !== null && $blobMeta === null) {
            throw DocumentTemplatesProblems::fromCode('blob_not_found', 404, 'Rendered blob pointer not found.');
        }

        $scanStatus = strtolower((string) ($blobMeta['scan_status'] ?? $input->scanStatus));
        if ($scanStatus !== 'clean') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'files.blob_not_clean',
                detail: sprintf('Rendered blob has scan_status="%s"; only clean blobs can be committed.', $scanStatus),
                httpStatusOverride: 422,
                legacyCode: 'blob_not_clean',
            );
        }

        if ($input->expectedSha256 !== null && isset($blobMeta['sha256_plain'])
            && ! hash_equals(strtolower($input->expectedSha256), strtolower((string) $blobMeta['sha256_plain']))) {
            throw DocumentTemplatesProblems::fromCode('sha256_mismatch', 422, 'Rendered blob SHA-256 mismatch.');
        }

        $commitPayload = [
            'account_id' => $accountId,
            'company_id' => $companyId,
            'render_job_id' => strtolower($input->renderJobId),
            'target_node_id' => strtolower($input->targetNodeId),
            'target_drive_id' => strtolower($input->targetDriveId),
            'blob_id' => strtolower($input->blobId),
            'expected_version' => $input->expectedVersion,
            'sha256' => strtolower((string) ($blobMeta['sha256_plain'] ?? $input->expectedSha256 ?? hash('sha256', $input->blobId))),
            'byte_size' => (int) ($blobMeta['byte_size'] ?? $input->byteSize),
            'file_name' => $input->fileName,
            'mime_type' => $input->mimeType,
            'target_cells' => self::OUTBOX_TARGET_CELLS,
        ];

        if ($this->revisionCommitter !== null) {
            $committed = ($this->revisionCommitter)($commitPayload, $ctx);
            if (($committed['occ_conflict'] ?? false) === true) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'files.occ_conflict',
                    detail: 'Optimistic concurrency conflict while committing rendered node revision.',
                    httpStatusOverride: 409,
                    legacyCode: 'occ_conflict',
                );
            }
            $revisionId = (string) ($committed['revision_id'] ?? $input->renderJobId);
            $vaulterRef = (string) ($committed['vaulter_ref'] ?? sprintf('vaulter:%s:%s:%s', $input->targetNodeId, $revisionId, $input->blobId));
            $txMs = (int) ($committed['tx_duration_ms'] ?? 1);
        } else {
            $revisionId = strtolower($input->renderJobId);
            $vaulterRef = sprintf('vaulter:%s:%s:%s', strtolower($input->targetNodeId), $revisionId, strtolower($input->blobId));
            $txMs = 1;
        }

        return new CommitRenderedRevisionOutput(
            renderJobId: strtolower($input->renderJobId),
            targetNodeId: strtolower($input->targetNodeId),
            revisionId: $revisionId,
            vaulterRef: $vaulterRef,
            status: 'committed',
            txDurationMs: $txMs,
            outboxEvents: ['files.revision.committed.v1', 'files.render.completed.v1'],
            outboxTargetCells: self::OUTBOX_TARGET_CELLS,
        );
    }
}

final readonly class CommitRenderedRevisionInput
{
    public function __construct(
        public string $renderJobId,
        public string $targetNodeId,
        public string $blobId,
        public string $targetDriveId = '00000000-0000-7000-8000-000000000000',
        public int $expectedVersion = 0,
        public string $scanStatus = 'clean',
        public ?string $expectedSha256 = null,
        public int $byteSize = 1,
        public string $fileName = 'rendered.pdf',
        public string $mimeType = 'application/pdf',
        public ?string $approvedProposalId = null,
    ) {}
}

final readonly class CommitRenderedRevisionOutput
{
    /**
     * @param list<string> $outboxEvents
     * @param list<string> $outboxTargetCells
     */
    public function __construct(
        public string $renderJobId,
        public string $targetNodeId,
        public string $revisionId,
        public string $vaulterRef,
        public string $status,
        public int $txDurationMs,
        public array $outboxEvents,
        public array $outboxTargetCells,
    ) {}
}
