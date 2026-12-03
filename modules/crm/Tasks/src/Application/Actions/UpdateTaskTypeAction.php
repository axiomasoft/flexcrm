<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskTypeInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task_type.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a task type')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/task-types/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class UpdateTaskTypeAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateTaskTypeInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $fields = PlanningInputMapper::collectProvided([], [
            'slug' => $in->slug,
            'parent_type_id' => PlanningInputMapper::uuidOrNull($in->parentTypeId),
            'requires_acceptance' => $in->requiresAcceptance,
            'is_archived' => $in->isArchived,
        ], $in->providedFields, requireAny: true);
        PlanningInputMapper::validateTaskTypeFields($fields);
        $this->service->update(PlanningResource::TaskType, strtolower($in->id), $fields);

        return new TasksPayloadOutput([]);
    }
}
