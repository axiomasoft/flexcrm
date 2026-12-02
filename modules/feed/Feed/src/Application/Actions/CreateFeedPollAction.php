<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{CreateFeedPollInput, CreateFeedPollOutput};
use FlexCrm\Modules\Feed\Application\Ports\{FeedIdGenerator, Polls};
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.polls.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Create a new feed poll with 2..20 options.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/polls', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/feed/polls/create', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'feed_create_poll', description: 'Create a single- or multi-option poll in the feed.')]
#[RequiresPermission('feed.post.create')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class CreateFeedPollAction
{
    public function __construct(
        private ?Polls $polls = null,
        private ?FeedIdGenerator $ids = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateFeedPollInput $input, OperationContext $ctx): CreateFeedPollOutput
    {
        if (trim($input->question) === '' || count($input->options) < 2 || count($input->options) > 20) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll', 'Poll requires a non-empty question and 2..20 options.');
        }
        if ($this->polls === null || $this->ids === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.polls_unavailable', 'Polls port is unavailable.');
        }

        return new CreateFeedPollOutput($this->ids->nextId(), $this->ids->nextId(), $input->isAnonymous);
    }
}
