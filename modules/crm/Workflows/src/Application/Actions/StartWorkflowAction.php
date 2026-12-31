<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use Closure;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowDefinitionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class StartWorkflowInput
{
    public function __construct(
        public string $definitionId,
        public string $entityType,
        public string $entityId,
        public string $contextJson = '{}',
        public ?string $correlationId = null,
        public int $causationDepth = 0,
    ) {}
}

final readonly class StartWorkflowOutput
{
    public function __construct(
        public string $executionId,
        public string $definitionId,
        public int $definitionVersion,
        public string $runtimeBackend,
        public ?string $externalRunId,
        public string $state,
    ) {}
}

#[Operation(
    id: 'workflows.executions.start',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Start a DAG approval/orchestration workflow execution.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/executions', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/workflows/executions/start', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'workflows_start_workflow',
    description: 'Start a workflow execution for a CRM entity under causation_depth <= 8.',
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.execution.start')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class StartWorkflowAction
{
    /**
     * @param (Closure(string): WorkflowRuntime)|null $runtimeSelector
     */
    public function __construct(
        private WorkflowDefinitionRepository $definitions,
        private WorkflowRuntime $defaultRuntime,
        private ?Closure $runtimeSelector = null,
    ) {}

    #[\NoDiscard]
    public function execute(StartWorkflowInput $input, OperationContext $ctx): StartWorkflowOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $envelope = new CausationEnvelope(
            correlationId: $input->correlationId ?? $ctx->operationId->value,
            causationId: $ctx->operationId->value,
            rawDepth: $input->causationDepth,
        );
        if ($envelope->exceedsMaxDepth()) {
            throw WorkflowsProblems::fromCode(
                'causation_depth_exceeded',
                422,
                sprintf('Workflow start rejected: causation_depth %d exceeds max depth %d.', $envelope->depth, CausationEnvelope::MAX_CHAIN_DEPTH),
            );
        }

        $version = $this->definitions->findActiveVersion($companyId, $input->definitionId)
            ?? throw WorkflowsProblems::fromCode('definition_not_found', 404, 'Active workflow definition version not found.');

        $context = json_decode($input->contextJson, true);
        if (! is_array($context)) {
            throw WorkflowsProblems::fromCode('invalid_context_json', 422, 'contextJson must be a valid JSON object.');
        }

        $runtime = $this->runtimeSelector !== null
            ? ($this->runtimeSelector)($version->runtimeBackend)
            : $this->defaultRuntime;

        $execution = $runtime->startExecution(
            version: $version,
            entityType: $input->entityType,
            entityId: $input->entityId,
            envelope: $envelope,
            ctx: $ctx,
            context: $context,
        );

        return new StartWorkflowOutput(
            executionId: $execution->id,
            definitionId: $execution->definitionId,
            definitionVersion: $execution->definitionVersion,
            runtimeBackend: $execution->runtimeBackend,
            externalRunId: $execution->externalRunId,
            state: $execution->state,
        );
    }
}
