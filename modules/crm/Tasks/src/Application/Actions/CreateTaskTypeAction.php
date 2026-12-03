<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskTypeInput;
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

#[Operation(id: 'tasks.task_type.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Create a task type')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/task-types', successStatus: 201)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class CreateTaskTypeAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(CreateTaskTypeInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $fields = PlanningInputMapper::collectProvided(
            ['slug' => $in->slug],
            [
                'parent_type_id' => PlanningInputMapper::uuidOrNull($in->parentTypeId),
                'requires_acceptance' => $in->requiresAcceptance,
                'is_archived' => $in->isArchived,
            ],
            $in->providedFields,
        );
        PlanningInputMapper::validateTaskTypeFields($fields);

        return new TasksPayloadOutput(['id' => $this->service->create(PlanningResource::TaskType, $fields)]);
    }
}
