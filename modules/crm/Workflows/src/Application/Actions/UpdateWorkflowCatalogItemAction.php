<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Dtos\UpdateWorkflowCatalogItemInput;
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
    id: 'workflows.catalog.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Update a workflow definition or template catalog item',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/processes/{catalog}/{id}')]
#[RequiresPermission('workflows.definition.edit')]
final readonly class UpdateWorkflowCatalogItemAction
{
    public function __construct(private WorkflowCatalog $catalog) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] UpdateWorkflowCatalogItemInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->catalog, ['definitions', 'templates'], true)) {
            throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404);
        }
        $values = [];
        if ($in->slug !== null) {
            $values['slug'] = $in->slug;
        }
        if ($in->kind !== null) {
            if (!in_array($in->kind, ['dag_workflow', 'task_approval', 'smart_process'], true)) {
                throw WorkflowsProblems::fromCode('validation_failed');
            }
            $values['kind'] = $in->kind;
        }
        if ($in->catalog === 'definitions' && $in->isActive !== null) {
            $values['is_active'] = $in->isActive;
        }
        if ($in->catalog === 'templates' && $in->blueprint !== null) {
            $values['blueprint'] = $in->blueprint;
        }

        return new WorkflowPayloadOutput($this->catalog->save(WorkflowRecord::from('proc_'.$in->catalog), strtolower($in->id), $values));
    }
}
