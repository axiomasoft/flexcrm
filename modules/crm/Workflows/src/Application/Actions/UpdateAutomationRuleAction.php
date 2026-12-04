<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class UpdateAutomationRuleInput
{
    public function __construct(
        #[FromRoute]
        public string $ruleId,
        public ?string $name = null,
        public ?string $status = null,
        public ?string $conditionsAstJson = null,
        public ?string $actionsSpecJson = null,
        public ?int $priority = null,
        public ?bool $recheckAfterDelay = null,
        public ?bool $abortOnStageExit = null,
    ) {}
}

final readonly class UpdateAutomationRuleOutput
{
    public function __construct(
        public string $ruleId,
        public string $name,
        public string $status,
        public int $priority,
        public int $consecutiveFailures,
    ) {}
}

#[Operation(
    id: 'automation.rules.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Update or pause/reset an existing stage automation rule (HITL destructive ConfirmationGate).',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/workflows/automation/rules/{ruleId}')]
#[ExposeWire(path: '/internal/v1/workflows/automation/update-rule', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'automation_update_rule',
    description: 'Update, pause, re-enable, or modify an automation rule (HITL destructive ConfirmationGate).',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.automation.manage', resourceParam: 'ruleId')]
#[RequiresEntitlement(featureKey: 'workflows.automation.enabled', appSlot: 'plan:base')]
final readonly class UpdateAutomationRuleAction
{
    public function __construct(
        private AutomationRuleRepository $rules,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateAutomationRuleInput $input, OperationContext $ctx): UpdateAutomationRuleOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $rule = $this->rules->findById($companyId, $input->ruleId) ?? throw new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'automation.rule_not_found',
            detail: sprintf('Automation rule "%s" was not found.', $input->ruleId),
        );

        if ($input->name !== null) {
            $rule->name = $input->name;
        }
        if ($input->status !== null) {
            if (! in_array($input->status, ['active', 'paused', 'circuit_open', 'app_suspended'], true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'automation.invalid_rule_status',
                    detail: sprintf('Invalid rule status "%s".', $input->status),
                );
            }
            $rule->status = $input->status;
            if ($input->status === 'active') {
                $rule->resetFailures();
            }
        }
        if ($input->conditionsAstJson !== null) {
            $ast = json_decode($input->conditionsAstJson, true);
            if (! is_array($ast)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'automation.invalid_spec_json',
                    detail: 'conditionsAstJson must be valid JSON.',
                );
            }
            $rule->conditionsAst = $ast;
        }
        if ($input->actionsSpecJson !== null) {
            $actions = json_decode($input->actionsSpecJson, true);
            if (! is_array($actions)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'automation.invalid_spec_json',
                    detail: 'actionsSpecJson must be valid JSON.',
                );
            }
            /** @var list<array<string, mixed>> $typedActions */
            $typedActions = array_values(array_filter($actions, 'is_array'));
            $rule->actionsSpec = $typedActions;
        }
        if ($input->priority !== null) {
            $rule->priority = max(0, min(10000, $input->priority));
        }
        if ($input->recheckAfterDelay !== null) {
            $rule->recheckAfterDelay = $input->recheckAfterDelay;
        }
        if ($input->abortOnStageExit !== null) {
            $rule->abortOnStageExit = $input->abortOnStageExit;
        }

        $saved = $this->rules->save($rule);

        return new UpdateAutomationRuleOutput(
            ruleId: $saved->id,
            name: $saved->name,
            status: $saved->status,
            priority: $saved->priority,
            consecutiveFailures: $saved->consecutiveFailures,
        );
    }
}
