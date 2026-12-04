<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Application\Services\RobotRegistryService;
use FlexCrm\Modules\Workflows\Application\Services\TwoPhaseConditionEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ResumeAutomationWakeupInput
{
    /**
     * @param array<string, mixed>|null $freshSnapshotOverride
     */
    public function __construct(
        public string $runId,
        public ?string $currentStageIdOverride = null,
        public ?array $freshSnapshotOverride = null,
    ) {}
}

final readonly class ResumeAutomationWakeupOutput
{
    public function __construct(
        public string $runId,
        public string $status,
        public bool $proceeded,
    ) {}
}

/**
 * Resumes a delayed automation run from `WakeupDriver` and runs Phase 2 condition & stage recheck.
 */
final readonly class ResumeAutomationWakeupAction
{
    public function __construct(
        private AutomationRunRepository $runs,
        private AutomationRuleRepository $rules,
        private TwoPhaseConditionEvaluator $evaluator,
        private AutomationAntiLoopService $antiLoop,
        private RobotRegistryService $robots,
        private EntityStageController $stageController,
    ) {}

    #[\NoDiscard]
    public function execute(ResumeAutomationWakeupInput $input, OperationContext $ctx): ResumeAutomationWakeupOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $run = $this->runs->findById($companyId, $input->runId) ?? throw new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'automation.run_not_found',
            detail: sprintf('Automation run "%s" not found.', $input->runId),
        );

        $rule = $this->rules->findById($companyId, $run->ruleId) ?? throw new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'automation.rule_not_found',
            detail: sprintf('Automation rule "%s" not found.', $run->ruleId),
        );

        $currentStageId = $input->currentStageIdOverride
            ?? $this->stageController->currentStageId($companyId, $run->entityRef);
        $freshSnapshot = $input->freshSnapshotOverride
            ?? $this->stageController->loadSnapshot($companyId, $run->entityRef);

        $phase2 = $this->evaluator->evaluatePhaseTwo(
            rule: $rule,
            stageIdAtStart: $run->stageIdAtStart,
            currentStageId: $currentStageId,
            freshSnapshot: $freshSnapshot,
        );

        if (! $phase2['proceed']) {
            $cancelStatus = $phase2['cancel_status'] ?? AutomationRunStatus::CancelledConditionDrift;
            $this->runs->updateStatus(
                companyId: $companyId,
                runId: $run->id,
                status: $cancelStatus,
                finishedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
            );

            return new ResumeAutomationWakeupOutput($run->id, $cancelStatus->value, false);
        }

        $envelope = new CausationEnvelope($run->correlationId, $run->causationId, $run->causationDepth);
        $finalStatus = $this->robots->executeRunFromStep(
            rule: $rule,
            run: $run,
            startStepIdx: $run->currentStepIdx,
            runs: $this->runs,
            antiLoop: $this->antiLoop,
            stageController: $this->stageController,
            envelope: $envelope,
            ctx: $ctx,
        );

        return new ResumeAutomationWakeupOutput($run->id, $finalStatus->value, true);
    }
}
