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

final readonly class HandleRobotCallbackInput
{
    /**
     * @param array<string, mixed> $outputPayload
     */
    public function __construct(
        public string $runId,
        public string $callbackToken,
        public bool $succeeded,
        public array $outputPayload = [],
        public ?string $errorCode = null,
        public ?string $errorDetail = null,
    ) {}
}

final readonly class HandleRobotCallbackOutput
{
    public function __construct(
        public string $runId,
        public string $status,
    ) {}
}

/**
 * Handles async waitpoint callbacks for partner app robots (`app.{vendor}_{slug}.{robot_code}`).
 */
final readonly class HandleRobotCallbackAction
{
    public function __construct(
        private AutomationRunRepository $runs,
        private AutomationRuleRepository $rules,
        private AutomationAntiLoopService $antiLoop,
        private RobotRegistryService $robots,
        private ?EntityStageController $stageController = null,
    ) {}

    #[\NoDiscard]
    public function execute(HandleRobotCallbackInput $input, OperationContext $ctx): HandleRobotCallbackOutput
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

        if ($run->status !== AutomationRunStatus::WaitingCallback) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'automation.invalid_callback_state',
                detail: 'Automation run is not waiting for a partner robot callback.',
            );
        }

        $expectedHash = $run->callbackSecretHash;
        $providedHash = $input->callbackToken !== '' ? hash('sha256', $input->callbackToken) : '';
        if (
            $expectedHash === null
            || $expectedHash === ''
            || $providedHash === ''
            || ! hash_equals(strtolower($expectedHash), $providedHash)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'automation.callback_token_mismatch',
                detail: 'Invalid or missing partner robot callback token.',
            );
        }

        $rule = $this->rules->findById($companyId, $run->ruleId) ?? throw new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'automation.rule_not_found',
            detail: sprintf('Automation rule "%s" not found.', $run->ruleId),
        );

        $stepConfig = $rule->actionsSpec[$run->currentStepIdx] ?? [];
        $robotCode = (string) ($stepConfig['robot_code'] ?? 'app.partner.callback');

        $this->runs->appendStepLog(new AutomationStepLog(
            id: UuidV7::generate(),
            accountId: $run->accountId,
            companyId: $companyId,
            runId: $run->id,
            stepIdx: $run->currentStepIdx,
            robotCode: $robotCode,
            providerAppId: isset($stepConfig['provider_app_id']) && is_string($stepConfig['provider_app_id']) ? $stepConfig['provider_app_id'] : null,
            status: $input->succeeded ? StepOutcomeState::Succeeded : StepOutcomeState::Failed,
            attempt: 2,
            outputSnapshot: $input->outputPayload,
            errorCode: $input->errorCode,
            errorDetail: $input->errorDetail,
        ));

        if (! $input->succeeded) {
            $_tripped = $this->antiLoop->recordStepFailure($rule);
            $this->runs->updateStatus(
                companyId: $companyId,
                runId: $run->id,
                status: AutomationRunStatus::Failed,
                finishedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
            );

            return new HandleRobotCallbackOutput($run->id, AutomationRunStatus::Failed->value);
        }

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

        return new HandleRobotCallbackOutput($run->id, $finalStatus->value);
    }
}
