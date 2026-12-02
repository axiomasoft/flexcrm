<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{ListChannelMessagesInput, ListChannelMessagesOutput, MessengerMessageItemDto};
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List messages in a channel respecting visible_from_message_id.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/channels/{channelId}/messages')]
#[ExposeWire(path: '/internal/v1/messenger/messages/list', allowedCallers: ['messenger', 'crm', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_discussion_list_messages', description: 'List messages in a permitted messenger channel.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class ListChannelMessagesQuery
{
    public function __construct(private ?ChatGateway $chat = null) {}

    #[\NoDiscard]
    public function execute(ListChannelMessagesInput $input, OperationContext $ctx): ListChannelMessagesOutput
    {
        if (!Uuid::isValid($input->channelId) || $input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_message_list_query', 'Channel message query parameters are invalid.');
        }
        if ($this->chat === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Chat gateway is unavailable.');
        }

        $page = $this->chat->messages($ctx->actorUserId->value, $input->channelId, $input->cursor);
        $rawItems = array_slice($page['items'] ?? [], 0, $input->limit);
        $items = array_map(
            static fn (array $row): MessengerMessageItemDto => new MessengerMessageItemDto(
                (string) ($row['id'] ?? ''),
                (string) ($row['channel_id'] ?? $input->channelId),
                (string) ($row['sender_id'] ?? ''),
                (string) ($row['body'] ?? ''),
                (int) ($row['position'] ?? 0),
                (string) ($row['metadata']['visibility'] ?? 'internal_team'),
                (string) ($row['created_at'] ?? ''),
            ),
            $rawItems,
        );

        return new ListChannelMessagesOutput($items, $page['next_cursor'] ?? null);
    }
}
