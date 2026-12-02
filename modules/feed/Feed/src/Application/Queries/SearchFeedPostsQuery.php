<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedPostSummaryDto, SearchFeedPostsInput, SearchFeedPostsOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.posts.search',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Search visible feed posts.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/posts/search')]
#[ExposeWire(path: '/internal/v1/feed/posts/search', allowedCallers: ['feed', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'feed_posts_search', description: 'Full-text search across visible feed posts.', readOnlyHint: true)]
#[RequiresPermission('feed.post.view')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class SearchFeedPostsQuery
{
    public function __construct(private ?FeedStreamQueryPort $stream = null) {}

    #[\NoDiscard]
    public function execute(SearchFeedPostsInput $input, OperationContext $ctx): SearchFeedPostsOutput
    {
        $query = trim($input->query);
        if ($query === '' || $input->limit < 1 || $input->limit > 50) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_search_query', 'Feed search query or limit is invalid.');
        }
        if ($this->stream === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.stream_unavailable', 'Feed stream port is unavailable.');
        }

        $rows = $this->stream->search(FeedOperationScope::access($ctx), $query, $input->limit);
        $items = array_map(
            static fn (array $row): FeedPostSummaryDto => new FeedPostSummaryDto(
                (string) ($row['post_id'] ?? ''),
                (string) ($row['kind'] ?? 'post'),
                (string) ($row['headline'] ?? $row['title'] ?? ''),
                (string) ($row['author_id'] ?? $ctx->actorUserId->value),
                (string) ($row['published_at'] ?? ''),
                (bool) ($row['requires_ack'] ?? false),
            ),
            $rows,
        );

        return new SearchFeedPostsOutput(array_values($items));
    }
}
