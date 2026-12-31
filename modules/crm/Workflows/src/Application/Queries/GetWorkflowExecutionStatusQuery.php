<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class GetWorkflowExecutionStatusInput
{
    public function __construct(
        #[FromRoute]
        public string $executionId,
    ) {}
}

final readonly class StepTokenSummaryOutput
{
    public function __construct(
        public string $tokenId,
        public string $nodeId,
        public string $nodeType,
        public string $status,
    ) {}
}

final readonly class GetWorkflowExecutionStatusOutput
{
    /**
     * @param list<StepTokenSummaryOutput> $tokens
     */
    public function __construct(
        public string $executionId,
        public string $definitionId,
        public int $definitionVersion,
        public string $entityType,
        public string $entityId,
        public string $runtimeBackend,
        public ?string $externalRunId,
        public string $state,
        public array $tokens,
    ) {}
}

#[Operation(
    id: 'workflows.executions.get_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Get current workflow execution state and active DAG step tokens.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/workflows/executions/{executionId}')]
#[ExposeWire(path: '/internal/v1/workflows/executions/get-status', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'workflows_get_execution_status',
    description: 'Read workflow execution status, runtime backend, and step token states.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.execution.view', resourceParam: 'executionId')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class GetWorkflowExecutionStatusQuery
{
    public function __construct(
        private WorkflowExecutionRepository $executions,
    ) {}

    #[\NoDiscard]
    public function execute(GetWorkflowExecutionStatusInput $input, OperationContext $ctx): GetWorkflowExecutionStatusOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $execution = $this->executions->findById($companyId, $input->executionId)
            ?? throw WorkflowsProblems::fromCode('execution_not_found', 404, 'Workflow execution not found.');

        $tokens = array_map(
            static fn ($t): StepTokenSummaryOutput => new StepTokenSummaryOutput(
                tokenId: $t->id,
                nodeId: $t->nodeId,
                nodeType: $t->nodeType,
                status: $t->status,
            ),
            $this->executions->listTokens($companyId, $execution->id),
        );

        return new GetWorkflowExecutionStatusOutput(
            executionId: $execution->id,
            definitionId: $execution->definitionId,
            definitionVersion: $execution->definitionVersion,
            entityType: $execution->entityType,
            entityId: $execution->entityId,
            runtimeBackend: $execution->runtimeBackend,
            externalRunId: $execution->externalRunId,
            state: $execution->state,
            tokens: $tokens,
        );
    }
}
