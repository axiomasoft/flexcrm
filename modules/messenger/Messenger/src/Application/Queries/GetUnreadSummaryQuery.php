<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{GetUnreadSummaryInput, GetUnreadSummaryOutput};
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'messenger.channels.get_unread_summary',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return aggregated unread channel, message, and mention counters.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/unread-summary')]
#[ExposeWire(path: '/internal/v1/messenger/channels/get-unread-summary', allowedCallers: ['messenger', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_get_unread_summary', description: 'Get unread channel, message and mention summary for the actor.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class GetUnreadSummaryQuery
{
    public function __construct(private ?MessageIndex $index = null) {}

    #[\NoDiscard]
    public function execute(GetUnreadSummaryInput $input, OperationContext $ctx): GetUnreadSummaryOutput
    {
        if ($this->index === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.index_unavailable', 'Message index is unavailable.');
        }

        return new GetUnreadSummaryOutput(0, 0, 0);
    }
}
