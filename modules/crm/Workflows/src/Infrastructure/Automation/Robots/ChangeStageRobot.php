<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Core robot `core.change_stage` moving the target CRM entity to a target stage while propagating `CausationEnvelope`.
 */
final readonly class ChangeStageRobot extends AbstractCoreRobot
{
    public function __construct(
        private ?EntityStageController $stageController = null,
    ) {}

    public function code(): string
    {
        return 'core.change_stage';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $targetStageId = (string) ($actionConfig['target_stage_id'] ?? '');
        if ($targetStageId === '') {
            return RobotStepResult::failed('automation.missing_target_stage', 'core.change_stage requires target_stage_id.');
        }

        $nextEnvelope = (new CausationEnvelope($run->correlationId, $run->causationId, $run->causationDepth))
            ->nextHop($run->id);

        if ($this->stageController !== null) {
            $ok = $this->stageController->transitionStage(
                companyId: $run->companyId,
                entityRef: $run->entityRef,
                targetStageId: $targetStageId,
                envelope: $nextEnvelope,
                ctx: $ctx,
            );
            if (! $ok) {
                return RobotStepResult::failed('automation.stage_transition_rejected', 'Stage transition was rejected.');
            }
        }

        return RobotStepResult::succeeded([
            'entity_ref' => $run->entityRef,
            'target_stage_id' => $targetStageId,
            'next_causation_depth' => $nextEnvelope->depth,
        ]);
    }
}
