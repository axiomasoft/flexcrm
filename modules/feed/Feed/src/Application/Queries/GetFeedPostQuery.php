<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{GetFeedPostInput, GetFeedPostOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'feed.posts.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Fetch a single visible feed post.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/posts/{postId}')]
#[ExposeWire(path: '/internal/v1/feed/posts/get', allowedCallers: ['feed', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'feed_post_get', description: 'Fetch a single feed post by UUID.', readOnlyHint: true)]
#[RequiresPermission('feed.post.view')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class GetFeedPostQuery
{
    public function __construct(private ?FeedStreamQueryPort $stream = null) {}

    #[\NoDiscard]
    public function execute(GetFeedPostInput $input, OperationContext $ctx): GetFeedPostOutput
    {
        if (!Uuid::isValid($input->postId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post_id', 'Post ID must be a valid UUID.');
        }
        if ($this->stream === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.stream_unavailable', 'Feed stream port is unavailable.');
        }

        $row = $this->stream->find(FeedOperationScope::access($ctx), $input->postId);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.post_not_found', 'Feed post was not found.');
        }

        return new GetFeedPostOutput(
            (string) ($row['post_id'] ?? $input->postId),
            (string) ($row['kind'] ?? 'post'),
            (string) ($row['body_plain'] ?? $row['title'] ?? ''),
            (string) ($row['author_id'] ?? ''),
            (string) ($row['published_at'] ?? ''),
            (bool) ($row['requires_ack'] ?? false),
            isset($row['group_id']) ? (string) $row['group_id'] : null,
        );
    }
}
