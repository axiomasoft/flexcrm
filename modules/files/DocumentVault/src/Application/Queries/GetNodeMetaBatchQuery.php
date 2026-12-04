<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Batch metadata query (`Wire #1`, `files.nodes.get_meta_batch`) with `FlexCrmDrivePermissionGuard::filterReadable()`
 * + RLS and strictly zero S3 I/O (`<= 5 ms`).
 */
#[Operation(
    id: 'files.nodes.get_meta_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Batch read metadata for 1..100 Vault nodes filtered by ACL and RLS (0 S3 I/O).',
)]
// Sub-cell logical callers (search, audit, verticals) map to canonical macro-cells (crm, ai, feed) per ExposeWire::ALLOWED_CALLER_CELLS.
#[ExposeWire(
    path: '/internal/v1/files/nodes/get-meta-batch',
    allowedCallers: ['messenger', 'feed', 'crm', 'ai'],
    mutation: false,
)]
#[RequiresPermission('wire.files.read_meta')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class GetNodeMetaBatchQuery
{
    public const int MAX_BATCH_SIZE = 100;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(GetNodeMetaBatchInput $input, OperationContext $ctx): GetNodeMetaBatchOutput
    {
        $count = count($input->nodeIds);
        if ($count < 1 || $count > self::MAX_BATCH_SIZE) {
            throw DocumentVaultProblems::fromCode(
                'invalid_batch_size',
                400,
                detail: sprintf('Batch size %d must be between 1 and %d.', $count, self::MAX_BATCH_SIZE),
            );
        }

        foreach ($input->nodeIds as $nodeId) {
            if (preg_match(self::UUID_PATTERN, $nodeId) !== 1) {
                throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Every nodeId must be a valid UUID.');
            }
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('tenant_mismatch', 403);
        $rawNodes = $this->nodes->findManyByIds($ctx->accountId->value, $companyId, $input->nodeIds);

        foreach ($rawNodes as $row) {
            $this->guard->assertTenantBinding($row, $ctx);
        }

        $readable = $this->guard->filterReadable($rawNodes, $ctx, 'view');
        $items = [];
        foreach ($readable as $row) {
            $items[] = new BatchNodeMetaDto(
                nodeId: (string) ($row['id'] ?? $row['node_id']),
                driveId: (string) $row['drive_id'],
                name: (string) $row['name'],
                kind: (string) ($row['kind'] ?? 'file'),
                mimeType: isset($row['mime_type']) ? (string) $row['mime_type'] : null,
                byteSize: isset($row['byte_size']) ? (int) $row['byte_size'] : null,
                sha256: isset($row['sha256_plain']) ? (string) $row['sha256_plain'] : (isset($row['sha256']) ? (string) $row['sha256'] : null),
            );
        }

        return new GetNodeMetaBatchOutput($items);
    }
}

final readonly class GetNodeMetaBatchInput
{
    /**
     * @param list<string> $nodeIds
     */
    public function __construct(public array $nodeIds) {}
}

final readonly class BatchNodeMetaDto
{
    public function __construct(
        public string $nodeId,
        public string $driveId,
        public string $name,
        public string $kind,
        public ?string $mimeType,
        public ?int $byteSize,
        public ?string $sha256,
    ) {}
}

final readonly class GetNodeMetaBatchOutput
{
    /**
     * @param list<BatchNodeMetaDto> $items
     */
    public function __construct(public array $items) {}
}
