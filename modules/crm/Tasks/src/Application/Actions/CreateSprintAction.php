<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateSprintInput;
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

#[Operation(id: 'tasks.sprint.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Create a task sprint')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/sprints', successStatus: 201)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class CreateSprintAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(CreateSprintInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $fields = PlanningInputMapper::collectProvided(
            [
                'name' => $in->name,
                'project_id' => PlanningInputMapper::requireUuid($in->projectId),
                'starts_at' => $in->startsAt,
                'ends_at' => $in->endsAt,
            ],
            [
                'goal' => $in->goal,
                'status' => $in->status,
            ],
            $in->providedFields,
        );
        PlanningInputMapper::validateSprintFields($fields);

        return new TasksPayloadOutput(['id' => $this->service->create(PlanningResource::Sprint, $fields)]);
    }
}
