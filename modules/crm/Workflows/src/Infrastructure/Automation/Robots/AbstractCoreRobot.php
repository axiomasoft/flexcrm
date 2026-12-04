<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use FlexCrm\Modules\Workflows\Domain\Contracts\RobotHandler;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\RobotStepResult;
use FlexCrm\Sdk\Operations\OperationContext;
use Throwable;

/**
 * Base class for first-party core automation robots sharing uniform exception wrapping and placeholder interpolation.
 */
abstract readonly class AbstractCoreRobot implements RobotHandler
{
    #[\NoDiscard]
    final public function execute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult {
        try {
            return $this->doExecute($rule, $run, $stepIdx, $actionConfig, $ctx);
        } catch (Throwable $e) {
            return RobotStepResult::failed(
                errorCode: 'automation.robot_execution_failed',
                errorDetail: $e->getMessage(),
            );
        }
    }

    /**
     * @param array<string, mixed> $actionConfig
     */
    abstract protected function doExecute(
        AutomationRule $rule,
        AutomationRun $run,
        int $stepIdx,
        array $actionConfig,
        OperationContext $ctx,
    ): RobotStepResult;

    /**
     * @param array<string, mixed> $snapshot
     */
    protected function interpolate(string $template, array $snapshot): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
            static function (array $m) use ($snapshot): string {
                $val = $snapshot[$m[1]] ?? null;
                if (is_scalar($val)) {
                    return (string) $val;
                }

                return '';
            },
            $template,
        );
    }
}
