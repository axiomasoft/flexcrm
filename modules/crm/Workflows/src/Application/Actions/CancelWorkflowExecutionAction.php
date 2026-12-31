<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use Closure;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowRuntime;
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

final readonly class CancelWorkflowExecutionInput
{
    public function __construct(
        #[FromRoute]
        public string $executionId,
        public string $reason = 'cancelled_by_user',
    ) {}
}

final readonly class CancelWorkflowExecutionOutput
{
    public function __construct(
        public string $executionId,
        public string $state,
        public ?string $finishedAtIso,
    ) {}
}

#[Operation(
    id: 'workflows.executions.cancel',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Cancel an active workflow execution (HITL destructive ConfirmationGate).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/executions/{executionId}/cancel')]
#[ExposeWire(path: '/internal/v1/workflows/executions/cancel', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'workflows_cancel_execution',
    description: 'Cancel a running or waiting workflow execution.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.execution.cancel', resourceParam: 'executionId')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class CancelWorkflowExecutionAction
{
    /**
     * @param (Closure(string): WorkflowRuntime)|null $runtimeSelector
     */
    public function __construct(
        private WorkflowExecutionRepository $executions,
        private WorkflowRuntime $defaultRuntime,
        private ?Closure $runtimeSelector = null,
    ) {}

    #[\NoDiscard]
    public function execute(CancelWorkflowExecutionInput $input, OperationContext $ctx): CancelWorkflowExecutionOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $execution = $this->executions->findById($companyId, $input->executionId)
            ?? throw WorkflowsProblems::fromCode('execution_not_found', 404, 'Workflow execution not found.');

        if ($execution->isTerminal()) {
            throw WorkflowsProblems::fromCode('execution_already_terminal', 409, 'Workflow execution is already in a terminal state.');
        }

        $runtime = $this->runtimeSelector !== null
            ? ($this->runtimeSelector)($execution->runtimeBackend)
            : $this->defaultRuntime;

        $cancelled = $runtime->cancelExecution($execution, $input->reason, $ctx);

        return new CancelWorkflowExecutionOutput(
            executionId: $cancelled->id,
            state: $cancelled->state,
            finishedAtIso: $cancelled->finishedAtIso,
        );
    }
}
