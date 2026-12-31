<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use Closure;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowRuntime;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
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

final readonly class SignalWorkflowExecutionInput
{
    public function __construct(
        #[FromRoute]
        public string $executionId,
        public string $signalName,
        public string $payloadJson = '{}',
    ) {}
}

final readonly class SignalWorkflowExecutionOutput
{
    public function __construct(
        public string $executionId,
        public string $signalName,
        public string $state,
    ) {}
}

#[Operation(
    id: 'workflows.executions.signal',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Send an external signal to a running workflow execution (REST/Wire only).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/executions/{executionId}/signal')]
#[ExposeWire(path: '/internal/v1/workflows/executions/signal', allowedCallers: ['crm', 'files', 'messenger'], mutation: true)]
#[RequiresPermission(permissionKey: 'workflows.execution.signal', resourceParam: 'executionId')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class SignalWorkflowExecutionAction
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
    public function execute(SignalWorkflowExecutionInput $input, OperationContext $ctx): SignalWorkflowExecutionOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $execution = $this->executions->findById($companyId, $input->executionId)
            ?? throw WorkflowsProblems::fromCode('execution_not_found', 404, 'Workflow execution not found.');

        $payload = json_decode($input->payloadJson, true);
        if (! is_array($payload)) {
            throw WorkflowsProblems::fromCode('invalid_payload_json', 422, 'payloadJson must be a valid JSON object.');
        }

        $runtime = $this->runtimeSelector !== null
            ? ($this->runtimeSelector)($execution->runtimeBackend)
            : $this->defaultRuntime;

        $updated = $runtime->signalExecution($execution, $input->signalName, $payload, $ctx);

        return new SignalWorkflowExecutionOutput(
            executionId: $updated->id,
            signalName: $input->signalName,
            state: $updated->state,
        );
    }
}
