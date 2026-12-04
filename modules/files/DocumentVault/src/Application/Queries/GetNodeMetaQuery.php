<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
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
 * Reads metadata, SHA-256 digest, and active LegalHold status of a single node (`files.nodes.get_meta`, MCP `files_get_node_meta`).
 */
#[Operation(
    id: 'files.nodes.get_meta',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read metadata, SHA-256, and LegalHold status of one visible Vault node (0 S3 I/O).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/nodes/{nodeId}')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/get-meta',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'files_get_node_meta',
    description: 'Read metadata, SHA-256 digest, and active LegalHold status for a visible Vault node.',
    readOnlyHint: true,
)]
#[RequiresPermission('files.node.view')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class GetNodeMetaQuery
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(GetNodeMetaInput $input, OperationContext $ctx): GetNodeMetaOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId UUID is required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $node = $this->nodes->findById($ctx->accountId->value, $companyId, $input->nodeId);
        if ($node === null) {
            throw DocumentVaultProblems::fromCode('node_not_found', 404);
        }

        $drive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $node['drive_id']);
        $this->guard->assertCanReadNode($node, $ctx, $drive, 'view');

        $legalHoldActive = ($node['legal_hold_active'] ?? false) === true
            || $this->nodes->hasActiveLegalHold($ctx->accountId->value, $companyId, $input->nodeId);

        return new GetNodeMetaOutput(
            nodeId: (string) ($node['id'] ?? $node['node_id'] ?? $input->nodeId),
            driveId: (string) $node['drive_id'],
            name: (string) $node['name'],
            kind: (string) ($node['kind'] ?? 'file'),
            mimeType: isset($node['mime_type']) ? (string) $node['mime_type'] : null,
            byteSize: isset($node['byte_size']) ? (int) $node['byte_size'] : null,
            sha256: isset($node['sha256_plain']) ? (string) $node['sha256_plain'] : (isset($node['sha256']) ? (string) $node['sha256'] : null),
            legalHoldActive: $legalHoldActive,
        );
    }
}

final readonly class GetNodeMetaInput
{
    public function __construct(public string $nodeId) {}
}

final readonly class GetNodeMetaOutput
{
    public function __construct(
        public string $nodeId,
        public string $driveId,
        public string $name,
        public string $kind,
        public ?string $mimeType,
        public ?int $byteSize,
        public ?string $sha256,
        public bool $legalHoldActive,
    ) {}
}
