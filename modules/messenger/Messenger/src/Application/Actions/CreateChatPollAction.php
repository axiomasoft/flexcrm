<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{CreateChatPollInput, CreateChatPollOutput};
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.polls.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create an interactive poll inside a messenger channel.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/channels/{channelId}/polls', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/messenger/polls/create', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'messenger_poll_create', description: 'Create a poll with multiple options inside a channel.')]
#[RequiresPermission('messenger.message.post_internal')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class CreateChatPollAction
{
    public function __construct(private ?ChatGateway $chat = null) {}

    #[\NoDiscard]
    public function execute(CreateChatPollInput $input, OperationContext $ctx): CreateChatPollOutput
    {
        if (!Uuid::isValid($input->channelId) || trim($input->question) === ''
            || count($input->options) < 2 || count($input->options) > 20 || trim($input->clientMessageId) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_poll_payload', 'Chat poll payload is invalid.');
        }
        if ($this->chat === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Chat gateway is unavailable.');
        }

        $message = $this->chat->createPoll(
            $ctx->actorUserId->value,
            $input->channelId,
            trim($input->question),
            array_values($input->options),
            $input->clientMessageId,
        );

        return new CreateChatPollOutput(
            (string) ($message['id'] ?? ''),
            (string) ($message['channel_id'] ?? $input->channelId),
        );
    }
}
