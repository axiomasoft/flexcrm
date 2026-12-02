<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{CreateFeedPostInput, CreateFeedPostOutput};
use FlexCrm\Modules\Feed\Application\Ports\{FeedIdGenerator, FeedPublication};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.posts.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Create a standard feed post in a group or company stream.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/posts', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/feed/posts/create', allowedCallers: ['feed', 'crm', 'ai'])]
#[ExposeMcp(name: 'feed_post_create', description: 'Create a new feed post in a group or company stream.')]
#[RequiresPermission('feed.post.create')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class CreateFeedPostAction
{
    public function __construct(
        private ?FeedPublication $publication = null,
        private ?FeedIdGenerator $ids = null,
        private ?PublishFeedPostAction $publisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateFeedPostInput $input, OperationContext $ctx): CreateFeedPostOutput
    {
        $body = trim($input->body);
        if ($body === '' || mb_strlen($body, 'UTF-8') > 16384) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post_body', 'Feed post body is invalid.');
        }
        if ($this->publication === null || $this->ids === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.publication_unavailable', 'Feed publication port is unavailable.');
        }

        $access = FeedOperationScope::access($ctx, ['soc.post.publish_company']);
        $postId = $this->ids->nextId();
        $surface = $input->groupId !== null ? 'group.feed' : 'company.feed';
        $target = $input->groupId ?? (string) $access->companyId();
        $post = new FeedPost($postId, 'post', mb_substr($body, 0, 120), $body, $surface, $target, null, false);

        if ($this->publisher !== null) {
            $this->publisher->handle($access, $post, $input->attachmentIds);
        } else {
            $this->publication->add($access, $post, 'sockit', $postId, null);
        }

        return new CreateFeedPostOutput($postId, gmdate(DATE_ATOM));
    }
}
