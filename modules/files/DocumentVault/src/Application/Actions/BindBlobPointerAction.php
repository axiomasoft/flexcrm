<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\UploadSessionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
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
 * Binds a scanned clean blob pointer to an entity node/revision (`Wire #7`, `files.blobs.bind_pointer`).
 */
#[Operation(
    id: 'files.blobs.bind_pointer',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Bind a malware-scanned clean blob pointer to a Vault node and revision.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/blobs/bind-pointer')]
// Sub-cell logical callers (templates, verticals) map to canonical macro-cells (files, crm) per ExposeWire::ALLOWED_CALLER_CELLS.
#[ExposeWire(
    path: '/internal/v1/files/blobs/bind-pointer',
    allowedCallers: ['messenger', 'feed', 'crm', 'files'],
    mutation: true,
)]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class BindBlobPointerAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private UploadSessionRepository $sessions,
        private ?DriveRepository $drives = null,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(BindBlobPointerInput $input, OperationContext $ctx): BindBlobPointerOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->uploadId) !== 1
            || preg_match(self::UUID_PATTERN, $input->nodeId) !== 1
            || preg_match(self::UUID_PATTERN, $input->revisionId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid uploadId, nodeId, and revisionId UUIDs are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $session = $this->sessions->findById($ctx->accountId->value, $companyId, $input->uploadId);
        if ($session === null) {
            throw DocumentVaultProblems::fromCode('blob_not_found', 404, detail: 'Upload blob session not found.');
        }

        if (isset($session['account_id']) && strtolower((string) $session['account_id']) !== strtolower($ctx->accountId->value)) {
            throw DocumentVaultProblems::fromCode('tenant_mismatch', 403, detail: 'Blob account binding mismatch.');
        }

        if ($ctx->channel === 'wire' && $ctx->callerCell === null) {
            throw DocumentVaultProblems::fromCode('caller_cell_forbidden', 403, detail: 'Wire bind_pointer requires a verified callerCell.');
        }

        $ownerCell = (string) ($session['caller_service'] ?? $input->ownerCell);
        if ($ctx->channel === 'wire' && ($ownerCell === '' || $ownerCell !== $ctx->callerCell)) {
            throw DocumentVaultProblems::fromCode('caller_cell_forbidden', 403, detail: 'Caller cell does not own this blob session.');
        }

        if ($this->drives !== null && isset($session['drive_id'])) {
            $drive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $session['drive_id']);
            if ($drive === null) {
                throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Session drive not found.');
            }
            $this->guard->assertPersonalDriveIsolation($drive, $ctx, $input->ownerEntityType, isWrite: true);
        }

        $scanStatus = (string) ($session['scan_status'] ?? 'pending');
        if ($scanStatus === 'pending') {
            throw DocumentVaultProblems::fromCode('blob_scan_pending', 425, retryable: true, detail: 'Malware scan is still pending.');
        }
        if ($scanStatus === 'infected') {
            throw DocumentVaultProblems::fromCode('blob_infected', 422, detail: 'Blob failed ClamAV malware scan.');
        }
        if ($scanStatus !== 'clean') {
            throw DocumentVaultProblems::fromCode('blob_scan_pending', 425, retryable: true, detail: 'Blob has not passed malware scan.');
        }

        $actualSha = strtolower((string) ($session['sha256_plain'] ?? $session['expected_sha256'] ?? ''));
        if ($input->expectedSha256 !== null && ($actualSha === '' || ! hash_equals(strtolower($input->expectedSha256), $actualSha))) {
            throw DocumentVaultProblems::fromCode('sha256_mismatch', 422, detail: 'Declared SHA-256 does not match scanned blob SHA-256.');
        }

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'upload_id' => strtolower($input->uploadId),
            'node_id' => strtolower($input->nodeId),
            'revision_id' => strtolower($input->revisionId),
            'owner_cell' => $ownerCell !== '' ? $ownerCell : $input->ownerCell,
            'owner_entity_type' => $input->ownerEntityType,
            'owner_entity_id' => strtolower($input->ownerEntityId),
            'expected_sha256' => $input->expectedSha256 !== null ? strtolower($input->expectedSha256) : null,
        ]))->value;

        $bound = $this->sessions->bindPointer(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            uploadId: $input->uploadId,
            nodeId: $input->nodeId,
            revisionId: $input->revisionId,
            ownerCell: $ownerCell !== '' ? $ownerCell : $input->ownerCell,
            ownerEntityType: $input->ownerEntityType,
            ownerEntityId: $input->ownerEntityId,
            expectedSha256: $input->expectedSha256,
            idempotencyKey: $ctx->idempotencyKey,
            jcsDigest: $jcsDigest,
        );

        $blobId = (string) ($bound['blob_id'] ?? $session['blob_id'] ?? $input->uploadId);
        $vaulterRef = (string) ($bound['vaulter_ref'] ?? sprintf('vaulter:%s:%s:%s', $ctx->accountId->value, $blobId, $input->nodeId));

        return new BindBlobPointerOutput(
            vaulterRef: $vaulterRef,
            nodeId: $input->nodeId,
            revisionId: $input->revisionId,
            scanStatus: 'clean',
            outboxEvents: ['files.upload.scan_completed.v1', 'files.node.created.v1'],
        );
    }
}

final readonly class BindBlobPointerInput
{
    public function __construct(
        public string $uploadId,
        public string $nodeId,
        public string $revisionId,
        public string $ownerCell = 'files',
        public string $ownerEntityType = 'files.node',
        public string $ownerEntityId = '',
        public ?string $expectedSha256 = null,
    ) {}
}

final readonly class BindBlobPointerOutput
{
    /**
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public string $vaulterRef,
        public string $nodeId,
        public string $revisionId,
        public string $scanStatus,
        public array $outboxEvents,
    ) {}
}
