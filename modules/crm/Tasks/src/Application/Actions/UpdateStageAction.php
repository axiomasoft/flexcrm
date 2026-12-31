<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateStageInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.stage.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a task board stage')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/stages/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class UpdateStageAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateStageInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $fields = PlanningInputMapper::collectProvided([], [
            'task_type_id' => PlanningInputMapper::uuidOrNull($in->taskTypeId),
            'name' => $in->name,
            'auto_status' => $in->autoStatus,
            'required_field_keys' => $in->requiredFieldKeys,
            'sort_order' => $in->sortOrder,
            'wip_limit' => $in->wipLimit,
        ], $in->providedFields, requireAny: true);
        PlanningInputMapper::validateStageFields($fields);
        $this->service->update(PlanningResource::Stage, strtolower($in->id), $fields);

        return new TasksPayloadOutput([]);
    }
}
