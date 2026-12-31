<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateSprintInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.sprint.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a task sprint')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/sprints/{id}', successStatus: 204)]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class UpdateSprintAction
{
    public function __construct(private PlanningRecordService $service) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateSprintInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $fields = PlanningInputMapper::collectProvided([], [
            'name' => $in->name,
            'goal' => $in->goal,
            'status' => $in->status,
            'starts_at' => $in->startsAt,
            'ends_at' => $in->endsAt,
        ], $in->providedFields, requireAny: true);
        PlanningInputMapper::validateSprintFields($fields);
        $this->service->update(PlanningResource::Sprint, strtolower($in->id), $fields);

        return new TasksPayloadOutput([]);
    }
}
