<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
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
 * Copy-on-write node pointer duplication into an EntityDrive/ProjectDrive (`Wire #3`, `files.nodes.copy_to_entity_drive`, `0` S3 copies).
 */
#[Operation(
    id: 'files.nodes.copy_to_entity_drive',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Copy a readable Vault node into an EntityDrive via CoW blob_id reference (0 S3 copy).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/files/nodes/{nodeId}/copy-to-entity-drive')]
// Sub-cell logical caller (templates) maps to canonical macro-cell (files) per ExposeWire::ALLOWED_CALLER_CELLS.
#[ExposeWire(
    path: '/internal/v1/files/nodes/copy-to-entity-drive',
    allowedCallers: ['messenger', 'feed', 'crm', 'ai', 'files'],
    mutation: true,
)]
#[RequiresPermission('files.node.create')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class CopyNodeToEntityDriveAction
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    #[\NoDiscard]
    public function execute(CopyNodeToEntityDriveInput $input, OperationContext $ctx): CopyNodeToEntityDriveOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1
            || preg_match(self::UUID_PATTERN, $input->targetDriveId) !== 1
            || ($input->targetParentId !== null && preg_match(self::UUID_PATTERN, $input->targetParentId) !== 1)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId and targetDriveId UUIDs are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $source = $this->nodes->findById($ctx->accountId->value, $companyId, $input->nodeId);
        if ($source === null) {
            throw DocumentVaultProblems::fromCode('source_not_found', 404, detail: 'Source node was not found.');
        }

        $sourceDrive = isset($source['drive_id']) ? $this->drives->findById($ctx->accountId->value, $companyId, (string) $source['drive_id']) : null;
        if ($sourceDrive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Source drive not found.');
        }
        $this->guard->assertCanReadNode($source, $ctx, $sourceDrive, 'view');

        $targetDrive = $this->drives->findById($ctx->accountId->value, $companyId, $input->targetDriveId);
        if ($targetDrive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Target drive not found.');
        }
        $this->guard->assertCanWriteDrive($targetDrive, $ctx);

        $byteSize = (int) ($source['byte_size'] ?? 0);
        if ($input->quotaRemainingBytes !== null && $byteSize > $input->quotaRemainingBytes) {
            throw DocumentVaultProblems::fromCode('quota_exceeded', 507, detail: 'Storage quota exceeded.');
        }

        $jcsDigest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue([
            'node_id' => strtolower($input->nodeId),
            'target_drive_id' => strtolower($input->targetDriveId),
            'target_parent_id' => $input->targetParentId !== null ? strtolower($input->targetParentId) : null,
            'new_name' => $input->newName,
        ]))->value;

        $copied = $this->nodes->copyCowNode(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            sourceNodeId: $input->nodeId,
            targetDriveId: $input->targetDriveId,
            targetParentId: $input->targetParentId,
            actorUserId: $ctx->actorUserId->value,
            newName: $input->newName,
            idempotencyKey: $ctx->idempotencyKey,
            jcsDigest: $jcsDigest,
        );

        return new CopyNodeToEntityDriveOutput(
            nodeId: (string) ($copied['id'] ?? $copied['node_id']),
            targetDriveId: $input->targetDriveId,
            blobId: (string) ($copied['blob_id'] ?? $source['blob_id'] ?? ''),
            s3CopiesPerformed: 0,
            outboxEvent: 'files.node.created.v1',
        );
    }
}

final readonly class CopyNodeToEntityDriveInput
{
    public function __construct(
        public string $nodeId,
        public string $targetDriveId,
        public ?string $targetParentId = null,
        public ?string $newName = null,
        public ?int $quotaRemainingBytes = null,
    ) {}
}

final readonly class CopyNodeToEntityDriveOutput
{
    public function __construct(
        public string $nodeId,
        public string $targetDriveId,
        public string $blobId,
        public int $s3CopiesPerformed,
        public string $outboxEvent,
    ) {}
}
