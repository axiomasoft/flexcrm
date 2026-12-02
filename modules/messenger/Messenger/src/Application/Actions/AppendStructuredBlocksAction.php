<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{AppendStructuredBlocksInput, AppendStructuredBlocksOutput};
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.append_structured_blocks',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Persist structured UI blocks from the AI cell into Chatom without exposing Chatom outside Messenger.',
)]
#[ExposeWire(path: '/internal/v1/messenger/messages/append-structured-blocks', allowedCallers: ['ai'])]
#[RequiresPermission('wire.messenger.append_blocks')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class AppendStructuredBlocksAction
{
    public function __construct(private ?SpaceChatGateway $chat = null) {}

    #[\NoDiscard]
    public function execute(AppendStructuredBlocksInput $input, OperationContext $ctx): AppendStructuredBlocksOutput
    {
        if (!Uuid::isValid($input->channelId) || trim($input->clientMessageId) === '' || $input->blocksJson === []) {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_structured_blocks', 'Structured blocks payload is invalid.');
        }
        if ($this->chat === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Chat gateway is unavailable.');
        }

        $message = $this->chat->sendToSpace(
            'default',
            $ctx->actorUserId->value,
            $input->channelId,
            json_encode($input->blocksJson, JSON_THROW_ON_ERROR),
            $input->clientMessageId,
            ['blocks' => $input->blocksJson],
        );

        return new AppendStructuredBlocksOutput(
            (string) ($message['id'] ?? ''),
            (string) ($message['channel_id'] ?? $input->channelId),
            (int) ($message['position'] ?? 1),
        );
    }
}
