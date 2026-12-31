<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskTypeInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
