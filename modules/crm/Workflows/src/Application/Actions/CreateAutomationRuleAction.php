<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Queries\DryRunAutomationRuleQuery;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CreateAutomationRuleInput
{
    /**
     * @param list<string> $watchedFields
     */
    public function __construct(
        public string $name,
        public string $entityType,
        public string $ruleKind,
        public string $triggerEvent,
        public ?string $dryRunReceiptId = null,
        public ?string $boardId = null,
        public ?string $stageId = null,
        public int $priority = 100,
        public array $watchedFields = [],
        public string $conditionsAstJson = '{"op":"always_true"}',
        public bool $recheckAfterDelay = true,
        public bool $abortOnStageExit = true,
        public string $reentryPolicy = 'once_per_correlation',
        public string $delaySpecJson = '{"mode":"immediate"}',
        public string $actionsSpecJson = '[]',
        public int $maxAiCreditsPerRun = 0,
        public int $dailyAiCreditCap = 0,
        public int $failureThreshold = 10,
    ) {}
}

final readonly class CreateAutomationRuleOutput
{
    public function __construct(
        public string $ruleId,
        public string $name,
        public string $ruleKind,
        public string $triggerEvent,
        public string $status,
    ) {}
}

#[Operation(
    id: 'automation.rules.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a stage automation rule after dry-run receipt validation and HITL ConfirmationGate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/automation/rules', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/workflows/automation/create-rule', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'automation_create_rule',
    description: 'Create an automation rule (requires HITL ConfirmationGate and valid 15-min dry_run_receipt_id).',
    idempotentHint: false,
)]
#[RequiresPermission(permissionKey: 'workflows.automation.manage')]
#[RequiresEntitlement(featureKey: 'workflows.automation.enabled', appSlot: 'plan:base')]
final readonly class CreateAutomationRuleAction
{
    /**
     * @param (Closure(): int)|null $clockEpoch
     */
    public function __construct(
        private AutomationRuleRepository $rules,
        private ?Closure $clockEpoch = null,
        private string $hmacSecret = 'flexcrm-automation-dryrun-key',
    ) {}

    #[\NoDiscard]
    public function execute(CreateAutomationRuleInput $input, OperationContext $ctx): CreateAutomationRuleOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $specHash = DryRunAutomationRuleQuery::computeSpecHash(
            companyId: $companyId,
            name: $input->name,
            entityType: $input->entityType,
            ruleKind: $input->ruleKind,
            triggerEvent: $input->triggerEvent,
            conditionsAstJson: $input->conditionsAstJson,
            actionsSpecJson: $input->actionsSpecJson,
        );
        $now = $this->clockEpoch !== null ? ($this->clockEpoch)() : time();

        if (
            $input->dryRunReceiptId === null
            || $input->dryRunReceiptId === ''
            || ! DryRunAutomationRuleQuery::verifySignedReceipt($input->dryRunReceiptId, $companyId, $specHash, $now, $this->hmacSecret)
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.dry_run_required',
                detail: 'Creating an automation rule requires a valid non-expired dry_run_receipt_id (TTL 15 min).',
            );
        }

        $kind = AutomationRuleKind::tryFrom($input->ruleKind) ?? throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'automation.invalid_rule_kind',
            detail: sprintf('Unsupported ruleKind "%s".', $input->ruleKind),
        );

        $conditionsAst = json_decode($input->conditionsAstJson, true);
        $delaySpec = json_decode($input->delaySpecJson, true);
        $actionsSpec = json_decode($input->actionsSpecJson, true);
        if (! is_array($conditionsAst) || ! is_array($delaySpec) || ! is_array($actionsSpec)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'automation.invalid_spec_json',
                detail: 'conditionsAstJson, delaySpecJson, and actionsSpecJson must be valid JSON.',
            );
        }

        /** @var list<array<string, mixed>> $typedActions */
        $typedActions = array_values(array_filter($actionsSpec, 'is_array'));

        $rule = new AutomationRule(
            id: UuidV7::generate(),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            name: $input->name,
            entityType: $input->entityType,
            boardId: $input->boardId,
            stageId: $input->stageId,
            priority: max(0, min(10000, $input->priority)),
            ruleKind: $kind,
            triggerEvent: $input->triggerEvent,
            watchedFields: $input->watchedFields,
            conditionsAst: $conditionsAst,
            recheckAfterDelay: $input->recheckAfterDelay,
            abortOnStageExit: $input->abortOnStageExit,
            reentryPolicy: $input->reentryPolicy,
            delaySpec: $delaySpec,
            actionsSpec: $typedActions,
            maxAiCreditsPerRun: max(0, $input->maxAiCreditsPerRun),
            dailyAiCreditCap: max(0, $input->dailyAiCreditCap),
            failureThreshold: max(1, min(100, $input->failureThreshold)),
            consecutiveFailures: 0,
            status: 'active',
            createdByUserId: $ctx->actorUserId->value,
        );

        $saved = $this->rules->save($rule);

        return new CreateAutomationRuleOutput(
            ruleId: $saved->id,
            name: $saved->name,
            ruleKind: $saved->ruleKind->value,
            triggerEvent: $saved->triggerEvent,
            status: $saved->status,
        );
    }
}
