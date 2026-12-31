<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Approval\Actions\DelegateApprovalAction;
use FlexCrm\Modules\Workflows\Application\Dtos\DelegateWorkflowApprovalInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.approval.delegate',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Delegate a pending workflow approval assignment to another user',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/approvals/{id}/delegate')]
#[ExposeMcp(
    name: 'workflows_delegate_approval',
    description: 'Delegate an active workflow approval assignment to a target user.',
    destructiveHint: true,
)]
#[RequiresPermission('workflows.approval.delegate')]
#[RequiresEntitlement(featureKey: 'tasks.approvals.enabled')]
final readonly class DelegateWorkflowApprovalAction
{
    public function __construct(private DelegateApprovalAction $delegate) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] DelegateWorkflowApprovalInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        return new WorkflowPayloadOutput(
            $this->delegate->execute(
                strtolower($in->id),
                strtolower($in->assignmentId),
                strtolower($in->targetUserId),
                $in->version,
            ),
        );
    }
}
