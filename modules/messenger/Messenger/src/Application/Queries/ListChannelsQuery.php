<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{ListChannelsInput, ListChannelsOutput};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'messenger.channels.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List channels visible to the authenticated actor.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/channels')]
#[ExposeWire(path: '/internal/v1/messenger/channels/list', allowedCallers: ['messenger', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_list_channels', description: 'List messenger channels accessible to the current actor.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class ListChannelsQuery
{
    public function __construct(private ?ChannelRepository $channels = null) {}

    #[\NoDiscard]
    public function execute(ListChannelsInput $input, OperationContext $ctx): ListChannelsOutput
    {
        if ($input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_limit', 'Channel list limit must be between 1 and 100.');
        }
        if ($this->channels === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.channels_unavailable', 'Channel repository is unavailable.');
        }

        return new ListChannelsOutput([], null);
    }
}
