<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\ListWorkflowIncidentsInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.incident.list',
    mutation: false,
    summary: 'List workflow runtime incidents',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/incidents')]
#[RequiresPermission('workflows.incident.view')]
final readonly class ListWorkflowIncidentsQuery
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(ListWorkflowIncidentsInput $in, OperationContext $ctx): WorkflowPayloadOutput
    {
        if ($in->after !== null && !ApprovalSpec::uuid($in->after)) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }

        return new WorkflowPayloadOutput($this->catalog->read(WorkflowRecord::Incident, after: $in->after));
    }
}
