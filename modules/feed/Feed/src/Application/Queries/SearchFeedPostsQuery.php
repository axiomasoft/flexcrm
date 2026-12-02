<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedPostSummaryDto, SearchFeedPostsInput, SearchFeedPostsOutput};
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
#[ExposeMcp(name: 'feed_search_posts', description: 'Full-text search across visible feed posts.', readOnlyHint: true)]
#[RequiresPermission('feed.post.view')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class SearchFeedPostsQuery
{
    public function __construct(private ?FeedStreamQueryPort $stream = null) {}

    #[\NoDiscard]
    public function execute(SearchFeedPostsInput $input, OperationContext $ctx): SearchFeedPostsOutput
    {
        if (trim($input->query) === '' || $input->limit < 1 || $input->limit > 50) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_search_query', 'Feed search query or limit is invalid.');
        }
        if ($this->stream === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.stream_unavailable', 'Feed stream port is unavailable.');
        }

        /** @var list<FeedPostSummaryDto> $items */
        $items = [];

        return new SearchFeedPostsOutput($items);
    }
}
