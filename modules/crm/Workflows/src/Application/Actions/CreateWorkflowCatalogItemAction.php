<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\CreateWorkflowCatalogItemInput;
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
    id: 'workflows.catalog.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Create a workflow definition or template catalog item',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/{catalog}', successStatus: 201)]
#[RequiresPermission('workflows.definition.edit')]
final readonly class CreateWorkflowCatalogItemAction
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] CreateWorkflowCatalogItemInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->catalog, ['definitions', 'templates'], true)
            || !in_array($in->kind, ['dag_workflow', 'task_approval', 'smart_process'], true)) {
            throw WorkflowsProblems::fromCode($in->catalog === 'definitions' || $in->catalog === 'templates' ? 'validation_failed' : 'WFL_NOT_FOUND',
                in_array($in->catalog, ['definitions', 'templates'], true) ? 422 : 404);
        }
        $values = ['slug' => $in->slug, 'kind' => $in->kind];
        if ($in->catalog === 'definitions' && $in->isActive !== null) {
            $values['is_active'] = $in->isActive;
        }
        if ($in->catalog === 'templates') {
            if ($in->blueprint === null) {
                throw WorkflowsProblems::fromCode('validation_failed');
            }
            $values['blueprint'] = $in->blueprint;
        }

        return new WorkflowPayloadOutput($this->catalog->save(WorkflowRecord::from('proc_'.$in->catalog), null, $values));
    }
}
