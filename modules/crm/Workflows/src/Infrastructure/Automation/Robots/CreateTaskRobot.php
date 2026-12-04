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
 * Core robot `core.create_task` spawning a task linked to the automation entity.
 */
final readonly class CreateTaskRobot extends AbstractCoreRobot
{
    /**
     * @param (Closure(array<string, mixed>, OperationContext): string)|null $taskCreator
     */
    public function __construct(
        private ?Closure $taskCreator = null,
    ) {}

    public function code(): string
    {
        return 'core.create_task';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $title = $this->interpolate((string) ($actionConfig['title'] ?? 'Automated task'), $run->triggerSnapshot);
        $assigneeId = isset($actionConfig['assignee_id']) && is_string($actionConfig['assignee_id'])
            ? $actionConfig['assignee_id']
            : $ctx->actorUserId->value;

        $payload = [
            'entity_ref' => $run->entityRef,
            'title' => $title,
            'assignee_id' => $assigneeId,
            'correlation_id' => $run->correlationId,
            'causation_depth' => $run->causationDepth + 1,
        ];

        $taskId = $this->taskCreator !== null
            ? (string) ($this->taskCreator)($payload, $ctx)
            : UuidV7::generate();

        return RobotStepResult::succeeded([
            'task_id' => $taskId,
            'title' => $title,
            'assignee_id' => $assigneeId,
        ]);
    }
}
