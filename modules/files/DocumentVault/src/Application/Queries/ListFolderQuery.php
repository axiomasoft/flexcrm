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
 * Lists up to 100 children inside a DocumentVault folder (`files.folders.list`, MCP `files_list_folder`).
 */
#[Operation(
    id: 'files.folders.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List up to 100 visible entries inside a DocumentVault folder (RLS + ACL filtered).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/folders/{folderId}/nodes')]
#[ExposeWire(
    path: '/internal/v1/files/folders/list',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'files_list_folder',
    description: 'List children of an authorized folder (up to 100 entries, RLS and ACL filtered).',
    readOnlyHint: true,
)]
#[RequiresPermission('files.node.view')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class ListFolderQuery
{
    public const int MAX_LIMIT = 100;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(ListFolderInput $input, OperationContext $ctx): ListFolderOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->driveId) !== 1
            || ($input->folderId !== null && preg_match(self::UUID_PATTERN, $input->folderId) !== 1)
            || ($input->after !== null && preg_match(self::UUID_PATTERN, $input->after) !== 1)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid driveId and folderId UUIDs are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $drive = $this->drives->findById($ctx->accountId->value, $companyId, $input->driveId);
        if ($drive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404);
        }
        $this->guard->assertPersonalDriveIsolation($drive, $ctx);

        if ($input->folderId !== null) {
            $folder = $this->nodes->findById($ctx->accountId->value, $companyId, $input->folderId);
            if ($folder === null) {
                throw DocumentVaultProblems::fromCode('node_not_found', 404);
            }
            $this->guard->assertCanReadNode($folder, $ctx, $drive, 'view');
        }

        $limit = max(1, min(self::MAX_LIMIT, $input->limit));
        $raw = $this->nodes->listChildren(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            driveId: $input->driveId,
            folderId: $input->folderId,
            afterId: $input->after,
            limit: $limit,
        );

        $readable = $this->guard->filterReadable($raw['items'], $ctx, 'view');
        $items = [];
        foreach (array_slice($readable, 0, self::MAX_LIMIT) as $row) {
            $items[] = new FolderChildDto(
                nodeId: (string) ($row['id'] ?? $row['node_id']),
                name: (string) $row['name'],
                kind: (string) ($row['kind'] ?? 'file'),
                mimeType: isset($row['mime_type']) ? (string) $row['mime_type'] : null,
                byteSize: isset($row['byte_size']) ? (int) $row['byte_size'] : null,
            );
        }

        return new ListFolderOutput(
            items: $items,
            nextCursor: $raw['next_cursor'],
        );
    }
}

final readonly class ListFolderInput
{
    public function __construct(
        public string $driveId,
        public ?string $folderId = null,
        public ?string $after = null,
        public int $limit = 100,
    ) {}
}

final readonly class FolderChildDto
{
    public function __construct(
        public string $nodeId,
        public string $name,
        public string $kind,
        public ?string $mimeType = null,
        public ?int $byteSize = null,
    ) {}
}

final readonly class ListFolderOutput
{
    /**
     * @param list<FolderChildDto> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
