<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class ListAutomationRulesInput
{
    public function __construct(
        #[FromQuery]
        public ?string $entityType = null,
        #[FromQuery]
        public ?string $boardId = null,
        #[FromQuery]
        public ?string $stageId = null,
        #[FromQuery]
        public ?string $status = null,
        #[FromQuery]
        public int $limit = 100,
    ) {}
}

final readonly class AutomationRuleItemOutput
{
    public function __construct(
        public string $ruleId,
        public string $name,
        public string $entityType,
        public ?string $boardId,
        public ?string $stageId,
        public string $ruleKind,
        public string $triggerEvent,
        public string $status,
        public int $priority,
        public int $consecutiveFailures,
    ) {}
}

final readonly class ListAutomationRulesOutput
{
    /**
     * @param list<AutomationRuleItemOutput> $rules
     */
    public function __construct(
        public array $rules,
        public int $total,
    ) {}
}

#[Operation(
    id: 'automation.rules.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'List stage automation rules (stage_trigger and stage_robots) for the active company.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/workflows/automation/rules')]
#[ExposeWire(path: '/internal/v1/workflows/automation/list-rules', allowedCallers: ['crm', 'ai'], mutation: false)]
#[RequiresPermission(permissionKey: 'workflows.automation.view')]
#[RequiresEntitlement(featureKey: 'workflows.automation.enabled', appSlot: 'plan:base')]
final readonly class ListAutomationRulesQuery
{
    public function __construct(
        private AutomationRuleRepository $rules,
    ) {}

    #[\NoDiscard]
    public function execute(ListAutomationRulesInput $input, OperationContext $ctx): ListAutomationRulesOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $limit = max(1, min(200, $input->limit));
        $items = $this->rules->listByCompany(
            companyId: $companyId,
            entityType: $input->entityType,
            boardId: $input->boardId,
            stageId: $input->stageId,
            status: $input->status,
            limit: $limit,
        );

        $mapped = array_map(
            static fn ($r): AutomationRuleItemOutput => new AutomationRuleItemOutput(
                ruleId: $r->id,
                name: $r->name,
                entityType: $r->entityType,
                boardId: $r->boardId,
                stageId: $r->stageId,
                ruleKind: $r->ruleKind->value,
                triggerEvent: $r->triggerEvent,
                status: $r->status,
                priority: $r->priority,
                consecutiveFailures: $r->consecutiveFailures,
            ),
            $items,
        );

        return new ListAutomationRulesOutput(
            rules: $mapped,
            total: count($mapped),
        );
    }
}
