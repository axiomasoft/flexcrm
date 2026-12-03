<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\ListWorkflowApprovalsInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.approval.list',
    mutation: false,
    summary: 'List pending workflow approval assignments visible to the actor',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/approvals')]
#[ExposeMcp(
    name: 'workflows_list_pending_approvals',
    description: 'List pending workflow approvals awaiting decision or delegation.',
    readOnlyHint: true,
)]
#[RequiresPermission('workflows.approval.view')]
#[RequiresEntitlement(featureKey: 'tasks.approvals.enabled')]
final readonly class ListWorkflowApprovalsQuery
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(ListWorkflowApprovalsInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($in->after !== null && !ApprovalSpec::uuid($in->after)) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }

        return new WorkflowPayloadOutput($this->catalog->read(WorkflowRecord::Assignment, after: $in->after));
    }
}
