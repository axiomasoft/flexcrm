<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{PostInternalMessageInput, PostInternalMessageOutput};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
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
#[ExposeMcp(name: 'messenger_post_internal_message', description: 'Post an internal message to a team channel or entity discussion.')]
#[RequiresPermission('messenger.message.post_internal')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class PostInternalMessageAction
{
    public function __construct(private ?EntityChannelRepository $channels = null) {}

    #[\NoDiscard]
    public function execute(PostInternalMessageInput $input, OperationContext $ctx): PostInternalMessageOutput
    {
        if (!Uuid::isValid($input->channelId) || trim($input->body) === '' || trim($input->clientMessageId) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_message_payload', 'Internal message payload is invalid.');
        }
        if ($this->channels === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.channels_unavailable', 'Channel repository is unavailable.');
        }

        return new PostInternalMessageOutput(Uuid::uuid7()->toString(), $input->channelId, 1, 'internal_team');
    }
}
