<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\DecideWorkflowApprovalInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Contracts\WorkflowSignal;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.approval.decide',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Approve or reject a pending workflow approval assignment',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/approvals/{id}/{decision}')]
#[ExposeMcp(
    name: 'workflows_submit_approval_decision',
    description: 'Submit an approve or reject decision for a workflow approval assignment.',
    destructiveHint: true,
)]
#[RequiresPermission('workflows.approval.decide')]
#[RequiresEntitlement(featureKey: 'tasks.approvals.enabled')]
final readonly class DecideWorkflowApprovalAction
{
    public function __construct(private WorkflowSignal $signals) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] DecideWorkflowApprovalInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->decision, ['approve', 'reject'], true)) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }
        $commandId = $ctx->idempotencyKey ?? $ctx->operationId->value;

        return new WorkflowPayloadOutput(
            $this->signals->signalApprovalDecision(
                strtolower($in->id),
                strtolower($in->assignmentId),
                $in->decision === 'approve',
                $commandId,
            ),
        );
    }
}
