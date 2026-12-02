<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{CreateFeedPostInput, CreateFeedPostOutput};
use FlexCrm\Modules\Feed\Application\Ports\{FeedIdGenerator, FeedPublication};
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
#[ExposeMcp(name: 'feed_create_post', description: 'Create a new feed post in a group or company stream.')]
#[RequiresPermission('feed.post.create')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class CreateFeedPostAction
{
    public function __construct(
        private ?FeedPublication $publication = null,
        private ?FeedIdGenerator $ids = null,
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

        return new CreateFeedPostOutput($this->ids->nextId(), gmdate(DATE_ATOM));
    }
}
