<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\DecideWorkflowApprovalInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Contracts\WorkflowSignal;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
