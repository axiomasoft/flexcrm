<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Services\SodConflictEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\ApprovalBallotRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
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

final readonly class SubmitApprovalDecisionInput
{
    public function __construct(
        #[FromRoute]
        public string $tokenId,
        public string $decision,
        public ?string $comment = null,
        public int $quorumWeight = 1,
    ) {}
}

final readonly class SubmitApprovalDecisionOutput
{
    public function __construct(
        public string $ballotId,
        public string $executionId,
        public string $decision,
        public string $quorumOutcome,
        public string $executionState,
        public bool $completedEventEmitted,
    ) {}
}

#[Operation(
    id: 'workflows.approvals.submit_decision',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Submit an approval ballot decision under SoD OOO expansion and weighted quorum evaluation.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/approvals/{tokenId}/decide')]
#[ExposeWire(path: '/internal/v1/workflows/approvals/submit-decision', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'workflows_submit_approval_decision',
    description: 'Approve, reject, or abstain on a workflow approval ballot (HITL + SoD + weighted quorum).',
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.approval.decide', resourceParam: 'tokenId')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class SubmitApprovalDecisionAction
{
    /**
     * @param (Closure(WorkflowExecution, OperationContext): void)|null $onExecutionCompleted
     */
    public function __construct(
        private ApprovalBallotRepository $ballots,
        private WorkflowExecutionRepository $executions,
        private SodConflictEvaluator $sodEvaluator,
        private ?Closure $onExecutionCompleted = null,
    ) {}

    #[\NoDiscard]
    public function execute(SubmitApprovalDecisionInput $input, OperationContext $ctx): SubmitApprovalDecisionOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $ballot = $this->ballots->findById($companyId, $input->tokenId)
            ?? throw WorkflowsProblems::fromCode('approval_ballot_not_found', 404, 'Approval ballot not found.');

        if ($ballot->decision !== null) {
            throw WorkflowsProblems::fromCode('approval_already_decided', 409, 'Approval ballot has already been decided.');
        }

        // Enforce Segregation of Duties including OOO delegation chain expansion
        $_sod = $this->sodEvaluator->assertNoSodConflict(
            companyId: $companyId,
            requesterUserId: $ballot->requesterUserId,
            intendedApproverUserId: $ballot->approverUserId,
            actingUserId: $ctx->actorUserId->value,
        );

        $nowIso = gmdate('Y-m-d\TH:i:s\Z');
        $ballot->decide($input->decision, $input->comment, $nowIso);
        $this->ballots->save($ballot);

        $stepBallots = $this->ballots->listByExecutionStep($companyId, $ballot->executionId, $ballot->stepKey);
        $quorumOutcome = $this->sodEvaluator->evaluateWeightedQuorum($stepBallots, max(1, $input->quorumWeight));

        $execution = $this->executions->findById($companyId, $ballot->executionId)
            ?? throw WorkflowsProblems::fromCode('execution_not_found', 404, 'Workflow execution not found.');

        $completedEventEmitted = false;
        if ($quorumOutcome === 'approved') {
            $execution = $this->executions->updateState($execution, 'completed', $nowIso);
            if ($this->onExecutionCompleted !== null) {
                ($this->onExecutionCompleted)($execution, $ctx);
            }
            $completedEventEmitted = true;
        } elseif ($quorumOutcome === 'rejected') {
            $execution = $this->executions->updateState($execution, 'rejected', $nowIso);
        }

        return new SubmitApprovalDecisionOutput(
            ballotId: $ballot->id,
            executionId: $execution->id,
            decision: $input->decision,
            quorumOutcome: $quorumOutcome,
            executionState: $execution->state,
            completedEventEmitted: $completedEventEmitted,
        );
    }
}
