<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Services;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Contracts\RobotHandler;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Registry mapping canonical robot codes (`core.*`, `ai.run_agent`, `app.{vendor}_{slug}.{robot_code}`)
 * to concrete `RobotHandler` implementations, plus shared step-execution pipeline.
 */
final class RobotRegistryService
{
    /** @var array<string, RobotHandler> */
    private array $handlers = [];

    /**
     * @param iterable<RobotHandler> $handlers
     */
    public function __construct(iterable $handlers = [])
    {
        foreach ($handlers as $handler) {
            $this->register($handler);
        }
    }

    public function register(RobotHandler $handler): void
    {
        $this->handlers[$handler->code()] = $handler;
    }

    #[\NoDiscard]
    public function resolve(string $robotCode): RobotHandler
    {
        $this->assertRegistered($robotCode);

        return $this->handlers[$robotCode] ?? $this->handlers['app.*'];
    }

    /** Validate the same exact or partner handler used during execution, before reserving a run. */
    public function assertRegistered(string $robotCode): void
    {
        if (isset($this->handlers[$robotCode]) || (str_starts_with($robotCode, 'app.') && isset($this->handlers['app.*']))) {
            return;
        }

        throw WorkflowsProblems::fromCode(
            'robot_not_found',
            422,
            sprintf('Automation robot "%s" is not registered.', $robotCode),
        );
    }

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public function registeredCodes(): array
    {
        $codes = array_keys($this->handlers);
        sort($codes, SORT_STRING);

        return $codes;
    }

    /**
     * Executes rule actions (`stage_trigger` transition or `stage_robots` pipeline starting at `$startStepIdx`).
     */
    #[\NoDiscard]
    public function executeRunFromStep(
        AutomationRule $rule,
        AutomationRun $run,
        int $startStepIdx,
        AutomationRunRepository $runs,
        AutomationAntiLoopService $antiLoop,
        ?EntityStageController $stageController,
        CausationEnvelope $envelope,
        OperationContext $ctx,
    ): AutomationRunStatus {
        if ($rule->ruleKind === AutomationRuleKind::StageTrigger) {
            if ($stageController !== null && $rule->stageId !== null) {
                $stageController->transitionStage(
                    companyId: $run->companyId,
                    entityRef: $run->entityRef,
                    targetStageId: $rule->stageId,
                    envelope: $envelope->nextHop($run->id),
                    ctx: $ctx,
                );
            }
            $runs->updateStatus(
                companyId: $run->companyId,
                runId: $run->id,
                status: AutomationRunStatus::Succeeded,
                currentStepIdx: 0,
                finishedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
            );
            $antiLoop->recordStepSuccess($rule);

            return AutomationRunStatus::Succeeded;
        }

        $runs->updateStatus($run->companyId, $run->id, AutomationRunStatus::Running, currentStepIdx: $startStepIdx);
        $actions = $rule->actionsSpec;
        $outputs = $run->stepOutputs;
        $hasFailure = false;

        for ($idx = $startStepIdx; $idx < count($actions); ++$idx) {
            $stepConfig = $actions[$idx];
            $robotCode = (string) ($stepConfig['robot_code'] ?? '');
            $startedNs = hrtime(true);
            $handler = $this->resolve($robotCode);
            $result = $handler->execute($rule, $run, $idx, $stepConfig, $ctx);
            $durationMs = max(0, intdiv(hrtime(true) - $startedNs, 1_000_000));

            $outputs[(string) $idx] = $result->output;
            $runs->appendStepLog(new AutomationStepLog(
                id: UuidV7::generate(),
                accountId: $run->accountId,
                companyId: $run->companyId,
                runId: $run->id,
                stepIdx: $idx,
                robotCode: $robotCode,
                providerAppId: isset($stepConfig['provider_app_id']) && is_string($stepConfig['provider_app_id']) ? $stepConfig['provider_app_id'] : null,
                status: $result->state,
                attempt: 1,
                durationMs: $durationMs,
                inputSnapshot: $stepConfig,
                outputSnapshot: $result->output,
                errorCode: $result->errorCode,
                errorDetail: $result->errorDetail,
            ));

            if ($result->state === StepOutcomeState::WaitingHitl) {
                $runs->updateStatus(
                    companyId: $run->companyId,
                    runId: $run->id,
                    status: AutomationRunStatus::WaitingHitl,
                    currentStepIdx: $idx,
                    hitlTokenId: $result->waitTokenId,
                    stepOutputs: $outputs,
                );

                return AutomationRunStatus::WaitingHitl;
            }

            if ($result->state === StepOutcomeState::WaitingCallback) {
                $rawToken = $result->waitTokenId ?? '';
                if ($rawToken === '') {
                    throw WorkflowsProblems::fromCode(
                        'missing_callback_token',
                        500,
                        'Partner robot entered waiting_callback without a callback token.',
                    );
                }

                $runs->updateStatus(
                    companyId: $run->companyId,
                    runId: $run->id,
                    status: AutomationRunStatus::WaitingCallback,
                    currentStepIdx: $idx,
                    stepOutputs: $outputs,
                    callbackSecretHash: hash('sha256', $rawToken),
                );

                return AutomationRunStatus::WaitingCallback;
            }

            if ($result->state === StepOutcomeState::Failed) {
                $hasFailure = true;
                $_tripped = $antiLoop->recordStepFailure($rule);
            }
        }

        $finalStatus = $hasFailure ? AutomationRunStatus::PartialFailure : AutomationRunStatus::Succeeded;
        if (! $hasFailure) {
            $antiLoop->recordStepSuccess($rule);
        }
        $runs->updateStatus(
            companyId: $run->companyId,
            runId: $run->id,
            status: $finalStatus,
            currentStepIdx: count($actions),
            stepOutputs: $outputs,
            finishedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
        );

        return $finalStatus;
    }
}
