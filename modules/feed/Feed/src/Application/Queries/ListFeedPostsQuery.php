<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedPostSummaryDto, ListFeedPostsInput, ListFeedPostsOutput};
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.posts.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List company or group feed posts.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/posts')]
#[ExposeWire(path: '/internal/v1/feed/posts/list', allowedCallers: ['feed', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'feed_list_posts', description: 'List visible feed posts in the company or a group.', readOnlyHint: true)]
#[RequiresPermission('feed.post.view')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class ListFeedPostsQuery
{
    public function __construct(private ?FeedStreamQueryPort $stream = null) {}

    #[\NoDiscard]
    public function execute(ListFeedPostsInput $input, OperationContext $ctx): ListFeedPostsOutput
    {
        if ($input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_limit', 'Feed list limit must be between 1 and 100.');
        }

        if ($this->stream === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.stream_unavailable', 'Feed stream port is unavailable.');
        }

        /** @var list<FeedPostSummaryDto> $items */
        $items = [];

        return new ListFeedPostsOutput($items, null);
    }
}
