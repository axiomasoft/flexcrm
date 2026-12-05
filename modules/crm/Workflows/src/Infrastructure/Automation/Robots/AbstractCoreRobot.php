<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation\Robots;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
        } catch (DomainProblem $error) {
            return RobotStepResult::failed($error->errorCode, $error->getMessage());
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
        $missing = [];
        $rendered = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
            static function (array $match) use ($snapshot, &$missing): string {
                $key = $match[1];
                if (! array_key_exists($key, $snapshot) || ! is_scalar($snapshot[$key])) {
                    $missing[$key] = true;

                    return '';
                }

                return (string) $snapshot[$key];
            },
            $template,
        );
        if (! is_string($rendered) || $missing !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.placeholder_unresolved',
                detail: 'A required placeholder is missing from the trigger snapshot.',
            );
        }

        return $rendered;
    }
}
