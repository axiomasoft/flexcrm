<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\GetWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.catalog.get',
    mutation: false,
    summary: 'Get a single workflow definition, draft, or template by ID',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/{catalog}/{id}')]
#[RequiresPermission('workflows.definition.view')]
final readonly class GetWorkflowCatalogItemQuery
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] GetWorkflowCatalogItemInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->catalog, ['definitions', 'drafts', 'templates'], true)) {
            throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
        }

        return new WorkflowPayloadOutput($this->catalog->read(WorkflowRecord::from('proc_'.$in->catalog), strtolower($in->id)));
    }
}
