<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\GetWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
