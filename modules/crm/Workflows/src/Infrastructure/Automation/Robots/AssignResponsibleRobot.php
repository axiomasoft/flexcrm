<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use Closure;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Core robot `core.assign_responsible` updating the entity's responsible user.
 */
final readonly class AssignResponsibleRobot extends AbstractCoreRobot
{
    /**
     * @param (Closure(string, string, string, OperationContext): void)|null $assigner
     */
    public function __construct(
        private ?Closure $assigner = null,
    ) {}

    public function code(): string
    {
        return 'core.assign_responsible';
    }

    protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        $responsibleUserId = (string) ($actionConfig['user_id'] ?? '');
        if ($responsibleUserId === '') {
            return RobotStepResult::failed('automation.missing_user_id', 'core.assign_responsible requires user_id.');
        }

        if ($this->assigner !== null) {
            ($this->assigner)($run->companyId, $run->entityRef, $responsibleUserId, $ctx);
        }

        return RobotStepResult::succeeded([
            'entity_ref' => $run->entityRef,
            'responsible_user_id' => $responsibleUserId,
        ]);
    }
}
