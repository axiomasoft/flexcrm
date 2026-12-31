<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Application\Dtos\GetWorkflowInstanceInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Contracts\WorkflowRuntime;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.instance.get',
    mutation: false,
    summary: 'Describe a workflow instance state and active steps',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/instances/{id}')]
#[RequiresPermission('workflows.instance.view')]
final readonly class GetWorkflowInstanceQuery
{
    public function __construct(private WorkflowRuntime $runtime) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] GetWorkflowInstanceInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        return new WorkflowPayloadOutput($this->runtime->describeInstance(strtolower($in->id)));
    }
}
