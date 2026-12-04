<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use Closure;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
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
 * MCP `office_search_content` — searches authorized document content (<= 20 fragments with `block_id`, <= 3000 tokens).
 */
#[Operation(
    id: 'collab.documents.search_content',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Search content fragments in visible collaborative documents.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/collab/documents/{nodeId}/search')]
#[ExposeWire(
    path: '/internal/v1/collab/documents/search-content',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'office_search_content',
    description: 'Search text fragments in visible Office documents (up to 20 fragments with block_id, max 3000 tokens).',
    readOnlyHint: true,
)]
#[RequiresPermission('collab.document.view')]
#[RequiresEntitlement(featureKey: 'collab.core.enabled', appSlot: 'addon:collab')]
final readonly class SearchDocumentContentQuery
{
    public const int MAX_FRAGMENTS = 20;
    public const int MAX_TOKENS = 3000;

    /**
     * @param Closure(string, string, ?string, string, int, OperationContext): list<array{block_id: string, text: string, node_id?: string}> $searchProvider
     */
    public function __construct(private Closure $searchProvider) {}

    #[\NoDiscard]
    public function execute(SearchDocumentContentInput $input, OperationContext $ctx): SearchDocumentContentOutput
    {
        $query = trim($input->query);
        if ($query === '' || mb_strlen($query) > 4096) {
            throw CollabProblems::validation('Search query must be 1..4096 characters.');
        }

        if ($input->nodeId !== null && ! PermissionScope::isUuid($input->nodeId)) {
            throw CollabProblems::validation('Optional nodeId must be a valid UUID.');
        }

        $limit = min(self::MAX_FRAGMENTS, max(1, $input->limit));
        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);

        $rawFragments = ($this->searchProvider)(
            $ctx->accountId->value,
            $companyId,
            $input->nodeId !== null ? strtolower($input->nodeId) : null,
            $query,
            $limit,
            $ctx,
        );

        $fragments = [];
        $usedTokens = 0;
        foreach ($rawFragments as $item) {
            if (count($fragments) >= self::MAX_FRAGMENTS) {
                break;
            }
            $blockId = (string) ($item['block_id'] ?? '');
            $text = (string) ($item['text'] ?? '');
            if ($blockId === '') {
                continue;
            }
            $estimatedTokens = self::estimateTokens($text);
            if ($usedTokens + $estimatedTokens > self::MAX_TOKENS) {
                break;
            }
            $usedTokens += $estimatedTokens;
            $fragments[] = [
                'block_id' => $blockId,
                'text' => $text,
                'node_id' => $item['node_id'] ?? $input->nodeId,
            ];
        }

        return new SearchDocumentContentOutput($fragments, $usedTokens);
    }

    private static function estimateTokens(string $text): int
    {
        $len = mb_strlen($text, 'UTF-8');

        return $len === 0 ? 0 : (int) ceil($len / 4);
    }
}

final readonly class SearchDocumentContentInput
{
    public function __construct(
        public string $query,
        public ?string $nodeId = null,
        public int $limit = 20,
    ) {}
}

final readonly class SearchDocumentContentOutput
{
    /**
     * @param list<array{block_id: string, text: string, node_id: ?string}> $fragments
     */
    public function __construct(
        public array $fragments,
        public int $estimatedTokens,
    ) {}
}
