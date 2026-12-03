<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\DeletePlanningRecordInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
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

#[Operation(id: 'tasks.task_type.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Delete a task type')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/task-types/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class DeleteTaskTypeAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeletePlanningRecordInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->service->delete(PlanningResource::TaskType, strtolower($in->id));

        return new TasksPayloadOutput([]);
    }
}
