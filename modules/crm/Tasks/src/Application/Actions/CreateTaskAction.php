<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\CreateTaskAction as LegacyCreateTaskAction;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.create', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Create a new task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/tasks', successStatus: 201)]
#[ExposeMcp(name: 'tasks_create_task', description: 'Create a new task in the active company scope.')]
#[RequiresPermission('tsk.task.create')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class CreateTaskAction
{
    public function __construct(private LegacyCreateTaskAction $action) {}

    #[\NoDiscard]
    public function execute(CreateTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $map = [
            'title' => $in->title,
            'assignee_id' => $in->assigneeId !== null ? strtolower($in->assigneeId) : null,
            'description' => $in->description,
            'project_id' => $in->projectId !== null ? strtolower($in->projectId) : null,
            'stage_id' => $in->stageId !== null ? strtolower($in->stageId) : null,
            'sprint_id' => $in->sprintId !== null ? strtolower($in->sprintId) : null,
            'task_type_id' => $in->taskTypeId !== null ? strtolower($in->taskTypeId) : null,
            'parent_task_id' => $in->parentTaskId !== null ? strtolower($in->parentTaskId) : null,
            'department_id' => $in->departmentId !== null ? strtolower($in->departmentId) : null,
            'requires_acceptance' => $in->requiresAcceptance,
            'due_at' => $in->dueAt,
            'custom_data' => $in->customData,
        ];
        $fields = [];
        foreach ($map as $key => $val) {
            if ($key === 'title' || $val !== null || in_array($key, $in->providedFields, true)) {
                $fields[$key] = $val;
            }
        }

        return new TasksPayloadOutput($this->action->execute($fields));
    }
}
