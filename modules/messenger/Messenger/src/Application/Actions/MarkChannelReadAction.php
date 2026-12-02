<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{MarkChannelReadInput, MarkChannelReadOutput};
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.channels.mark_read',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Advance the caller read watermark in a channel.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/channels/{channelId}/mark-read')]
#[ExposeWire(path: '/internal/v1/messenger/channels/mark-read', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'messenger_discussion_mark_read', description: 'Mark messages as read up to the given message ID.', idempotentHint: true)]
#[RequiresPermission('messenger.channel.read')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class MarkChannelReadAction
{
    public function __construct(private ?MessageIndex $index = null) {}

    #[\NoDiscard]
    public function execute(MarkChannelReadInput $input, OperationContext $ctx): MarkChannelReadOutput
    {
        if (!Uuid::isValid($input->channelId) || !Uuid::isValid($input->messageId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_watermark_payload', 'Channel ID and message ID must be valid UUIDs.');
        }
        if ($this->index === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.index_unavailable', 'Message index is unavailable.');
        }

        $this->index->markRead($input->channelId, $ctx->actorUserId->value, $input->messageId);

        return new MarkChannelReadOutput($input->channelId, $input->messageId);
    }
}
