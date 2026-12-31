<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateStageInput;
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
