<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Dto\{ToggleMessageReactionInput, ToggleMessageReactionOutput};
use FlexCrm\Modules\Messenger\Application\Ports\ChatGateway;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'messenger.messages.toggle_reaction',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Toggle an emoji reaction on an accessible message.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/messenger/messages/{messageId}/reactions/toggle')]
#[ExposeWire(path: '/internal/v1/messenger/messages/toggle-reaction', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'messenger_discussion_toggle_reaction', description: 'Toggle an emoji reaction on a messenger message.', idempotentHint: true)]
#[RequiresPermission('messenger.message.react')]
#[RequiresEntitlement(featureKey: 'messenger.core.enabled', appSlot: 'plan:base')]
final readonly class ToggleMessageReactionAction
{
    public function __construct(private ?ChatGateway $chat = null) {}

    #[\NoDiscard]
    public function execute(ToggleMessageReactionInput $input, OperationContext $ctx): ToggleMessageReactionOutput
    {
        if (!Uuid::isValid($input->messageId) || trim($input->emoji) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'messenger.invalid_reaction_payload', 'Message ID and emoji are required.');
        }
        if ($this->chat === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.chat_unavailable', 'Chat gateway is unavailable.');
        }

        $emoji = trim($input->emoji);
        $this->chat->react($ctx->actorUserId->value, $input->messageId, $emoji);

        return new ToggleMessageReactionOutput($input->messageId, $emoji, true);
    }
}
