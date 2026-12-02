<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{SendExternalOmnichannelReplyInput, SendExternalOmnichannelReplyOutput};
use FlexCrm\Modules\Messenger\Application\Services\Omnichannel\WriteOmnichannelMessage;
use FlexCrm\Modules\Messenger\Application\Support\MessengerOperationScope;
use FlexCrm\Modules\Messenger\Domain\Omnichannel\OmnichannelMessageKind;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.omnichannel.send_external_reply',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Send an external customer-facing reply via S05 durable egress intent with mandatory HITL gate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/omnichannel/channels/{channelId}/reply', successStatus: 202)]
#[ExposeWire(path: '/internal/v1/messenger/omnichannel/send-external-reply', allowedCallers: ['messenger', 'crm', 'ai'])]
#[ExposeMcp(name: 'messenger_omnichannel_send_external_reply', description: 'Queue an external reply to a customer on an omnichannel binding.', destructiveHint: true)]
#[RequiresPermission('messenger.omnichannel.reply_external')]
#[RequiresEntitlement(featureKey: 'messenger.omnichannel.enabled', appSlot: 'plan:base')]
final readonly class SendExternalOmnichannelReplyAction
{
    public function __construct(private ?WriteOmnichannelMessage $messages = null) {}

    #[\NoDiscard]
    public function execute(SendExternalOmnichannelReplyInput $input, OperationContext $ctx): SendExternalOmnichannelReplyOutput
    {
        if (!Uuid::isValid($input->bindingId) || trim($input->body) === '' || trim($input->clientMessageId) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_reply_payload', 'External reply payload is invalid.');
        }
        if ($this->messages === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.omnichannel_unavailable', 'Omnichannel writer is unavailable.');
        }

        $access = MessengerOperationScope::access($ctx, ['comms.omnichannel.reply']);
        $message = $this->messages->handle(
            $access,
            $input->bindingId,
            trim($input->body),
            $input->clientMessageId,
            OmnichannelMessageKind::ExternalReply,
        );

        return new SendExternalOmnichannelReplyOutput(
            (string) ($message['id'] ?? ''),
            (string) ($message['metadata']['visibility'] ?? 'external_client'),
            (bool) ($message['metadata']['egress_eligible'] ?? true),
        );
    }
}
