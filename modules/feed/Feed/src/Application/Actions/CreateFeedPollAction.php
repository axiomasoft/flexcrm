<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{CreateFeedPollInput, CreateFeedPollOutput};
use FlexCrm\Modules\Feed\Application\Ports\{FeedIdGenerator, Polls};
use FlexCrm\Modules\Feed\Application\Services\PollService;
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\{FeedPost, PollDefinition};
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
#[ExposeMcp(name: 'feed_poll_create', description: 'Create a single- or multi-option poll in the feed.')]
#[RequiresPermission('feed.post.create')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class CreateFeedPollAction
{
    public function __construct(
        private ?Polls $polls = null,
        private ?FeedIdGenerator $ids = null,
        private ?PollService $pollService = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateFeedPollInput $input, OperationContext $ctx): CreateFeedPollOutput
    {
        $question = trim($input->question);
        if ($question === '' || count($input->options) < 2 || count($input->options) > 20) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll', 'Poll requires a non-empty question and 2..20 options.');
        }
        if ($this->polls === null || $this->ids === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.polls_unavailable', 'Polls port is unavailable.');
        }

        $access = FeedOperationScope::access($ctx, ['soc.post.create']);
        $postId = $this->ids->nextId();
        $pollId = $this->ids->nextId();
        $poll = new PollDefinition(
            $pollId,
            $question,
            array_values($input->options),
            $input->isAnonymous,
            false,
            false,
            5,
            new DateTimeImmutable('+7 days'),
        );

        if ($this->pollService !== null) {
            $post = new FeedPost(
                $postId,
                'poll',
                $question,
                null,
                'company.feed',
                $access->companyId(),
                null,
                false,
            );
            $pollId = $this->pollService->create($access, $post, $poll);
        } else {
            $this->polls->create($postId, $access->companyId(), $poll, null);
        }

        return new CreateFeedPollOutput($pollId, $postId, $input->isAnonymous);
    }
}
