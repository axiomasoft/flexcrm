<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Queries;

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
 * Searches visible nodes (`files.nodes.search`, MCP `files_search_nodes`), capped at 50 nodes,
 * `<= 2 500` tokens (~10 000 bytes), keyset cursor, and RLS + ACL filtering.
 */
#[Operation(
    id: 'files.nodes.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Search visible nodes up to 50 items with keyset pagination and <= 2500 token budget.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/files/nodes/search')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/search',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'files_search_nodes',
    description: 'Search visible nodes using the active role and ACL commit watermark.',
    readOnlyHint: true,
)]
#[RequiresPermission('files.node.view')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class SearchNodesQuery
{
    public const int MAX_LIMIT = 50;
    public const int MAX_TOKEN_BUDGET = 2_500;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private NodeRepository $nodes,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
    ) {}

    #[\NoDiscard]
    public function execute(SearchNodesInput $input, OperationContext $ctx): SearchNodesOutput
    {
        $query = trim($input->query);
        if ($query === '' || iconv_strlen($query, 'UTF-8') > 255) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Search query must be 1..255 characters.');
        }
        if ($input->driveId !== null && preg_match(self::UUID_PATTERN, $input->driveId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid driveId UUID.');
        }
        if ($input->after !== null && preg_match(self::UUID_PATTERN, $input->after) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Invalid keyset cursor UUID.');
        }

        $limit = max(1, min(self::MAX_LIMIT, $input->limit));
        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);

        $raw = $this->nodes->search(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            driveId: $input->driveId,
            query: $query,
            afterId: $input->after,
            limit: $limit,
        );

        $readable = $this->guard->filterReadable($raw['items'], $ctx, 'view');
        $items = [];
        $approxTokens = 0;

        foreach ($readable as $row) {
            $item = new SearchNodeItemDto(
                nodeId: (string) ($row['id'] ?? $row['node_id']),
                driveId: (string) $row['drive_id'],
                name: (string) $row['name'],
                kind: (string) ($row['kind'] ?? 'file'),
                mimeType: isset($row['mime_type']) ? (string) $row['mime_type'] : null,
                byteSize: isset($row['byte_size']) ? (int) $row['byte_size'] : null,
            );
            $itemTokens = max(1, intdiv(strlen((string) json_encode($item)), 4));
            if ($items !== [] && ($approxTokens + $itemTokens) > self::MAX_TOKEN_BUDGET) {
                break;
            }
            $approxTokens += $itemTokens;
            $items[] = $item;
            if (count($items) >= self::MAX_LIMIT) {
                break;
            }
        }

        return new SearchNodesOutput(
            items: $items,
            nextCursor: $raw['next_cursor'],
        );
    }
}

final readonly class SearchNodesInput
{
    public function __construct(
        public string $query,
        public ?string $driveId = null,
        public ?string $after = null,
        public int $limit = 50,
    ) {}
}

final readonly class SearchNodeItemDto
{
    public function __construct(
        public string $nodeId,
        public string $driveId,
        public string $name,
        public string $kind,
        public ?string $mimeType = null,
        public ?int $byteSize = null,
    ) {}
}

final readonly class SearchNodesOutput
{
    /**
     * @param list<SearchNodeItemDto> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
