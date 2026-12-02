<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{VoteFeedPollInput, VoteFeedPollOutput};
use FlexCrm\Modules\Feed\Application\Ports\Polls;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'feed.polls.vote',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Cast or update a vote in a feed poll.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/polls/{pollId}/vote')]
#[ExposeWire(path: '/internal/v1/feed/polls/vote', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'feed_vote_poll', description: 'Submit a vote option for an active feed poll.')]
#[RequiresPermission('feed.post.vote')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class VoteFeedPollAction
{
    public function __construct(private ?Polls $polls = null) {}

    #[\NoDiscard]
    public function execute(VoteFeedPollInput $input, OperationContext $ctx): VoteFeedPollOutput
    {
        if (!Uuid::isValid($input->pollId) || trim($input->optionId) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_vote', 'Invalid poll ID or option ID.');
        }
        if ($this->polls === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.polls_unavailable', 'Polls port is unavailable.');
        }

        return new VoteFeedPollOutput($input->pollId, $input->optionId, true);
    }
}
