<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{ListOmnichannelChannelsInput, ListOmnichannelChannelsOutput, OmnichannelChannelItemDto};
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelMessages;
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'messenger.omnichannel.list_channels',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List omnichannel external conversation bindings.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/omnichannel/channels')]
#[ExposeWire(path: '/internal/v1/messenger/omnichannel/list-channels', allowedCallers: ['messenger', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_omnichannel_list_channels', description: 'List omnichannel external channel bindings.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.omnichannel.enabled', appSlot: 'plan:base')]
final readonly class ListOmnichannelChannelsQuery
{
    public function __construct(private ?OmnichannelMessages $omnichannel = null) {}

    #[\NoDiscard]
    public function execute(ListOmnichannelChannelsInput $input, OperationContext $ctx): ListOmnichannelChannelsOutput
    {
        if ($input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_limit', 'Omnichannel list limit must be between 1 and 100.');
        }
        if ($this->omnichannel === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_unavailable', 'Omnichannel repository is unavailable.');
        }

        $access = MessengerOperationScope::access($ctx, ['comms.messenger.enabled', 'comms.channel.read']);
        $rows = $this->omnichannel->listBindings($access->companyId, $input->cursor, $input->limit + 1);
        $hasNext = count($rows) > $input->limit;
        $rows = array_slice($rows, 0, $input->limit);
        $items = array_map(
            static fn (object $row): OmnichannelChannelItemDto => new OmnichannelChannelItemDto(
                (string) ($row->id ?? ''),
                (string) ($row->chatom_channel_id ?? ''),
                (string) ($row->provider ?? ''),
                (string) ($row->status ?? ''),
                isset($row->customer_service_window_expires_at) ? (string) $row->customer_service_window_expires_at : null,
            ),
            $rows,
        );
        $nextCursor = $hasNext && $items !== [] ? $items[count($items) - 1]->bindingId : null;

        return new ListOmnichannelChannelsOutput($items, $nextCursor);
    }
}
