<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedPostSummaryDto, ListFeedPostsInput, ListFeedPostsOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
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
#[ExposeMcp(name: 'feed_posts_list', description: 'List visible feed posts in the company or a group.', readOnlyHint: true)]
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

        $page = $this->stream->page(FeedOperationScope::access($ctx), $input->cursor, $input->limit);
        $items = [];
        foreach (['sticky_mandatory_ack', 'sticky_pinned', 'items'] as $section) {
            foreach ($page[$section] ?? [] as $row) {
                $r = (array) $row;
                $items[] = new FeedPostSummaryDto(
                    (string) ($r['post_id'] ?? ''),
                    (string) ($r['kind'] ?? 'post'),
                    mb_substr((string) ($r['body_plain'] ?? $r['title'] ?? ''), 0, 200),
                    (string) ($r['author_id'] ?? $ctx->actorUserId->value),
                    (string) ($r['published_at'] ?? ''),
                    (bool) ($r['requires_ack'] ?? false),
                );
            }
        }

        return new ListFeedPostsOutput(array_slice($items, 0, $input->limit), $page['next_cursor'] ?? null);
    }
}
