<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Core robot `core.send_chat_message` dispatching notifications/discussion posts via Outbox/Messenger.
 */
final readonly class SendChatMessageRobot extends AbstractCoreRobot
{
    /**
     * @param (Closure(array<string, mixed>, OperationContext): string)|null $messageSender
     */
    public function __construct(
        private ?Closure $messageSender = null,
    ) {}

    public function code(): string
    {
        return 'core.send_chat_message';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $body = $this->interpolate((string) ($actionConfig['message'] ?? ''), $run->triggerSnapshot);
        if (trim($body) === '') {
            return RobotStepResult::failed('automation.empty_message', 'core.send_chat_message requires a non-empty message.');
        }

        $payload = [
            'entity_ref' => $run->entityRef,
            'channel' => (string) ($actionConfig['channel'] ?? 'entity_discussion'),
            'message' => $body,
            'correlation_id' => $run->correlationId,
        ];

        $messageId = $this->messageSender !== null
            ? (string) ($this->messageSender)($payload, $ctx)
            : UuidV7::generate();

        return RobotStepResult::succeeded([
            'message_id' => $messageId,
            'channel' => $payload['channel'],
        ]);
    }
}
