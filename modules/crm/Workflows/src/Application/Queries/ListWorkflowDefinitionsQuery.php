<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListWorkflowDefinitionsInput
{
    public function __construct(
        #[FromQuery]
        public ?string $entityType = null,
        #[FromQuery]
        public int $limit = 50,
    ) {}
}

final readonly class WorkflowDefinitionItemOutput
{
    public function __construct(
        public string $definitionId,
        public string $code,
        public string $title,
        public string $entityType,
        public int $activeVersion,
        public string $status,
    ) {}
}

final readonly class ListWorkflowDefinitionsOutput
{
    /**
     * @param list<WorkflowDefinitionItemOutput> $definitions
     */
    public function __construct(
        public array $definitions,
        public int $total,
    ) {}
}

#[Operation(
    id: 'workflows.definitions.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'List active workflow definitions visible in the active company.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/workflows/definitions')]
#[ExposeWire(path: '/internal/v1/workflows/definitions/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'workflows_list_definitions',
    description: 'List workflow approval and orchestration definitions for the active company.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.definition.view')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class ListWorkflowDefinitionsQuery
{
    public function __construct(
        private WorkflowDefinitionRepository $definitions,
    ) {}

    #[\NoDiscard]
    public function execute(ListWorkflowDefinitionsInput $input, OperationContext $ctx): ListWorkflowDefinitionsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $limit = max(1, min(100, $input->limit));
        $items = $this->definitions->listActive($companyId, $input->entityType, $limit);
        $mapped = array_map(
            static fn ($def): WorkflowDefinitionItemOutput => new WorkflowDefinitionItemOutput(
                definitionId: $def->id,
                code: $def->code,
                title: $def->title,
                entityType: $def->entityType,
                activeVersion: $def->activeVersion,
                status: $def->status,
            ),
            $items,
        );

        return new ListWorkflowDefinitionsOutput(
            definitions: $mapped,
            total: count($mapped),
        );
    }
}
