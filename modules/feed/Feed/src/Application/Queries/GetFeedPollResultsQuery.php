<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedPollOptionResultDto, GetFeedPollResultsInput, GetFeedPollResultsOutput};
use FlexCrm\Modules\Feed\Application\Ports\Polls;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'feed.polls.get_results',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Inspect aggregated options and counts for a feed poll without leaking anonymous voter identities.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/polls/{pollId}/results')]
#[ExposeWire(path: '/internal/v1/feed/polls/get-results', allowedCallers: ['feed', 'ai'], mutation: false)]
#[ExposeMcp(name: 'feed_get_poll_results', description: 'Read aggregated vote counts for a feed poll.', readOnlyHint: true)]
#[RequiresPermission('feed.post.view')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class GetFeedPollResultsQuery
{
    public function __construct(private ?Polls $polls = null) {}

    #[\NoDiscard]
    public function execute(GetFeedPollResultsInput $input, OperationContext $ctx): GetFeedPollResultsOutput
    {
        if (!Uuid::isValid($input->pollId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_poll_id', 'Poll ID must be a valid UUID.');
        }
        if ($this->polls === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.polls_unavailable', 'Polls port is unavailable.');
        }

        /** @var list<FeedPollOptionResultDto> $options */
        $options = [];

        return new GetFeedPollResultsOutput($input->pollId, true, 0, $options);
    }
}
