<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Core robot `core.start_workflow` bridging `Automation` into `DagEngine` (`WorkflowRuntime`)
 * while enforcing `CausationEnvelope` (`causation_depth <= 8`).
 */
final readonly class StartWorkflowRobot extends AbstractCoreRobot
{
    public function __construct(
        private ?WorkflowDefinitionRepository $definitions = null,
        private ?WorkflowRuntime $runtime = null,
    ) {}

    public function code(): string
    {
        return 'core.start_workflow';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $definitionId = (string) ($actionConfig['definition_id'] ?? '');
        if ($definitionId === '') {
            return RobotStepResult::failed('automation.missing_definition_id', 'core.start_workflow requires definition_id.');
        }

        $nextEnvelope = (new CausationEnvelope($run->correlationId, $run->causationId, $run->causationDepth))
            ->nextHop($run->id);
        if ($nextEnvelope->exceedsMaxDepth()) {
            return RobotStepResult::failed('automation.halted_max_depth', 'Cannot start workflow: causation_depth > 8.');
        }

        if ($this->definitions === null || $this->runtime === null) {
            return RobotStepResult::failed('automation.workflow_bridge_unavailable', 'Workflow runtime bridge is not configured.');
        }

        $version = $this->definitions->findActiveVersion($run->companyId, $definitionId);
        if ($version === null) {
            return RobotStepResult::failed('workflows.definition_not_found', 'Active workflow definition version not found.');
        }

        [$entityType, $entityId] = explode(':', $run->entityRef, 2);
        $execution = $this->runtime->startExecution(
            version: $version,
            entityType: $entityType,
            entityId: $entityId,
            envelope: $nextEnvelope,
            ctx: $ctx,
            context: $run->triggerSnapshot,
        );

        return RobotStepResult::succeeded([
            'execution_id' => $execution->id,
            'state' => $execution->state,
            'causation_depth' => $nextEnvelope->depth,
        ]);
    }
}
