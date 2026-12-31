<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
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
