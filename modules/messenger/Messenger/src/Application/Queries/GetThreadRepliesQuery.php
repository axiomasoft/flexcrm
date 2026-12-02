<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{GetThreadRepliesInput, GetThreadRepliesOutput, MessengerMessageItemDto};
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.threads.get_replies',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List replies in a message thread.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/messenger/messages/{messageId}/replies')]
#[ExposeWire(path: '/internal/v1/messenger/threads/get-replies', allowedCallers: ['messenger', 'ai'], mutation: false)]
#[ExposeMcp(name: 'messenger_discussion_get_thread_replies', description: 'List thread replies for a parent message.', readOnlyHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class GetThreadRepliesQuery
{
    public function __construct(private ?ChatGateway $chat = null) {}

    #[\NoDiscard]
    public function execute(GetThreadRepliesInput $input, OperationContext $ctx): GetThreadRepliesOutput
    {
        if (!Uuid::isValid($input->messageId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_message_id', 'Parent messageId must be a valid UUID.');
        }
        if ($this->chat === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Chat gateway is unavailable.');
        }

        $page = $this->chat->messages($ctx->actorUserId->value, $input->messageId, $input->cursor);
        $rawItems = array_slice($page['items'] ?? [], 0, $input->limit);
        $items = array_map(
            static fn (array $row): MessengerMessageItemDto => new MessengerMessageItemDto(
                (string) ($row['id'] ?? ''),
                (string) ($row['channel_id'] ?? $input->messageId),
                (string) ($row['sender_id'] ?? ''),
                (string) ($row['body'] ?? ''),
                (int) ($row['position'] ?? 0),
                (string) ($row['metadata']['visibility'] ?? 'internal_team'),
                (string) ($row['created_at'] ?? ''),
            ),
            $rawItems,
        );

        return new GetThreadRepliesOutput($items, $page['next_cursor'] ?? null);
    }
}
