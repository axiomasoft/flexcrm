<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Application\Services\RobotRegistryService;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ResumeAutomationHitlInput
{
    public function __construct(
        public string $runId,
        public string $hitlTokenId,
        public bool $approved,
        public ?string $reason = null,
    ) {}
}

final readonly class ResumeAutomationHitlOutput
{
    public function __construct(
        public string $runId,
        public string $status,
    ) {}
}

/**
 * Resumes an automation run paused at `waiting_hitl` after `ConfirmationGate` resolution.
 */
final readonly class ResumeAutomationHitlAction
{
    public function __construct(
        private AutomationRunRepository $runs,
        private AutomationRuleRepository $rules,
        private AutomationAntiLoopService $antiLoop,
        private RobotRegistryService $robots,
        private ?EntityStageController $stageController = null,
    ) {}

    #[\NoDiscard]
    public function execute(ResumeAutomationHitlInput $input, OperationContext $ctx): ResumeAutomationHitlOutput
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

        if ($run->status !== AutomationRunStatus::WaitingHitl || $run->hitlTokenId !== $input->hitlTokenId) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'automation.invalid_hitl_state',
                detail: 'Automation run is not awaiting the supplied HITL token.',
            );
        }

        $rule = $this->rules->findById($companyId, $run->ruleId) ?? throw new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'automation.rule_not_found',
            detail: sprintf('Automation rule "%s" not found.', $run->ruleId),
        );

        $stepConfig = $rule->actionsSpec[$run->currentStepIdx] ?? [];
        $robotCode = (string) ($stepConfig['robot_code'] ?? 'ai.run_agent');

        if (! $input->approved) {
            $this->runs->appendStepLog(new AutomationStepLog(
                id: UuidV7::generate(),
                accountId: $run->accountId,
                companyId: $companyId,
                runId: $run->id,
                stepIdx: $run->currentStepIdx,
                robotCode: $robotCode,
                providerAppId: null,
                status: StepOutcomeState::RejectedByHitl,
                attempt: 2,
                errorCode: 'automation.hitl_rejected',
                errorDetail: $input->reason ?? 'Rejected by HITL approver.',
            ));
            $this->runs->updateStatus(
                companyId: $companyId,
                runId: $run->id,
                status: AutomationRunStatus::Failed,
                finishedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
            );

            return new ResumeAutomationHitlOutput($run->id, AutomationRunStatus::Failed->value);
        }

        $this->runs->appendStepLog(new AutomationStepLog(
            id: UuidV7::generate(),
            accountId: $run->accountId,
            companyId: $companyId,
            runId: $run->id,
            stepIdx: $run->currentStepIdx,
            robotCode: $robotCode,
            providerAppId: null,
            status: StepOutcomeState::Succeeded,
            attempt: 2,
            outputSnapshot: ['hitl_approved' => true, 'approved_by' => $ctx->actorUserId->value],
        ));

        $envelope = new CausationEnvelope($run->correlationId, $run->causationId, $run->causationDepth);
        $finalStatus = $this->robots->executeRunFromStep(
            rule: $rule,
            run: $run,
            startStepIdx: $run->currentStepIdx + 1,
            runs: $this->runs,
            antiLoop: $this->antiLoop,
            stageController: $this->stageController,
            envelope: $envelope,
            ctx: $ctx,
        );

        return new ResumeAutomationHitlOutput($run->id, $finalStatus->value);
    }
}
