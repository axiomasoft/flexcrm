<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\ListWorkflowCatalogInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Approval\ApprovalSpec;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.catalog.list',
    mutation: false,
    summary: 'List workflow definitions, drafts, or templates',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/processes/{catalog}')]
#[RequiresPermission('workflows.definition.view')]
final readonly class ListWorkflowCatalogQuery
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] ListWorkflowCatalogInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->catalog, ['definitions', 'drafts', 'templates'], true)) {
            throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
        }
        if ($in->after !== null && !ApprovalSpec::uuid($in->after)) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }

        return new WorkflowPayloadOutput($this->catalog->read(WorkflowRecord::from('proc_'.$in->catalog), after: $in->after));
    }
}
