<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{PostInternalMessageInput, PostInternalMessageOutput};
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Services\MessengerMessages;
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.post_internal',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Post an internal team message into a channel (rejecting read_only_merged channels).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/channels/{channelId}/messages', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/messenger/messages/post-internal', allowedCallers: ['messenger', 'crm', 'ai'])]
#[ExposeMcp(name: 'messenger_discussion_post_internal_message', description: 'Post an internal message to a team channel or entity discussion.')]
#[RequiresPermission('messenger.message.post_internal')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class PostInternalMessageAction
{
    public function __construct(
        private ?EntityChannelRepository $channels = null,
        private ?MessengerMessages $messages = null,
        private ?ChatGateway $chat = null,
    ) {}

    #[\NoDiscard]
    public function execute(PostInternalMessageInput $input, OperationContext $ctx): PostInternalMessageOutput
    {
        if (!Uuid::isValid($input->channelId) || trim($input->body) === '' || trim($input->clientMessageId) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_message_payload', 'Internal message payload is invalid.');
        }
        if ($this->channels === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.channels_unavailable', 'Channel repository is unavailable.');
        }

        $body = trim($input->body);
        if ($this->messages !== null) {
            $access = MessengerOperationScope::access($ctx, ['comms.messenger.enabled', 'comms.channel.post']);
            $message = $this->messages->send($access, $input->channelId, $body, $input->clientMessageId);
        } elseif ($this->chat !== null) {
            $message = $this->chat->send($ctx->actorUserId->value, $input->channelId, $body, $input->clientMessageId);
        } else {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.messages_unavailable', 'Messenger message service is unavailable.');
        }

        return new PostInternalMessageOutput(
            (string) ($message['id'] ?? ''),
            (string) ($message['channel_id'] ?? $input->channelId),
            (int) ($message['position'] ?? 1),
            (string) ($message['metadata']['visibility'] ?? 'internal_team'),
        );
    }
}
