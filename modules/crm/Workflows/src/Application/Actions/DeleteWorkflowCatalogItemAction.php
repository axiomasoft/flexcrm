<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\DeleteWorkflowCatalogItemInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.catalog.delete',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Delete a workflow definition, draft, or template catalog item',
)]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/processes/{catalog}/{id}', successStatus: 204)]
#[RequiresPermission('workflows.definition.edit')]
final readonly class DeleteWorkflowCatalogItemAction
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] DeleteWorkflowCatalogItemInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->catalog, ['definitions', 'drafts', 'templates'], true)) {
            throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
        }
        $this->catalog->delete(WorkflowRecord::from('proc_'.$in->catalog), strtolower($in->id));

        return new WorkflowPayloadOutput([]);
    }
}
