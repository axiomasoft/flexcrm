<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Approval\Actions\DelegateApprovalAction;
use FlexCrm\Modules\Workflows\Application\Dtos\DelegateWorkflowApprovalInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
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
