<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract implemented by every core & partner automation robot (`CF-04`).
 */
interface RobotHandler
{
    public function code(): string;

    /**
     * @param array<string, mixed> $actionConfig
     */
    #[\NoDiscard]
    public function execute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult;
}
