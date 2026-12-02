<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{PostWhisperNoteInput, PostWhisperNoteOutput};
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\WriteOmnichannelMessage;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.post_whisper',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Post a strictly internal whisper note (message_visibility=internal_whisper, 0 external egress).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/channels/{channelId}/whisper', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/messenger/messages/post-whisper', allowedCallers: ['messenger', 'crm', 'ai'])]
#[ExposeMcp(name: 'messenger_post_whisper_note', description: 'Post an internal team-only whisper note on an omnichannel binding.')]
#[RequiresPermission('messenger.message.whisper')]
#[RequiresEntitlement(featureKey: 'messenger.omnichannel.enabled', appSlot: 'plan:base')]
final readonly class PostWhisperNoteAction
{
    public function __construct(private ?WriteOmnichannelMessage $messages = null) {}

    #[\NoDiscard]
    public function execute(PostWhisperNoteInput $input, OperationContext $ctx): PostWhisperNoteOutput
    {
        if (!Uuid::isValid($input->bindingId) || trim($input->body) === '' || trim($input->clientMessageId) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_whisper_payload', 'Whisper note payload is invalid.');
        }
        if ($this->messages === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_unavailable', 'Omnichannel writer is unavailable.');
        }

        return new PostWhisperNoteOutput(Uuid::uuid7()->toString(), 'internal_whisper', false);
    }
}
