<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{GetThreadRepliesInput, GetThreadRepliesOutput};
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
#[ExposeMcp(name: 'messenger_get_thread_replies', description: 'List thread replies for a parent message.', readOnlyHint: true)]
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

        return new GetThreadRepliesOutput([], null);
    }
}
