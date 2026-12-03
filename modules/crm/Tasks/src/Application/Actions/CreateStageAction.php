<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateStageInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.stage.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Create a task board stage')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/stages', successStatus: 201)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class CreateStageAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(CreateStageInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $fields = PlanningInputMapper::collectProvided(
            ['name' => $in->name, 'project_id' => PlanningInputMapper::requireUuid($in->projectId)],
            [
                'task_type_id' => PlanningInputMapper::uuidOrNull($in->taskTypeId),
                'auto_status' => $in->autoStatus,
                'required_field_keys' => $in->requiredFieldKeys,
                'sort_order' => $in->sortOrder,
                'wip_limit' => $in->wipLimit,
            ],
            $in->providedFields,
        );
        PlanningInputMapper::validateStageFields($fields);

        return new TasksPayloadOutput(['id' => $this->service->create(PlanningResource::Stage, $fields)]);
    }
}
