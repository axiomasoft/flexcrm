<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\UpdateTaskAction as LegacyUpdateTaskAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.update', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Update a task')]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/tasks/{id}')]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class UpdateTaskAction
{
    public function __construct(private LegacyUpdateTaskAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UpdateTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $map = [
            'title' => $in->title,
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
            if ($in->providedFields !== [] ? in_array($key, $in->providedFields, true) : $val !== null) {
                $fields[$key] = $val;
            }
        }
        if ($fields === []) {
            throw TaskRuleViolation::invalidInput('Invalid task input.', 'validation_failed');
        }

        return new TasksPayloadOutput($this->action->execute(strtolower($in->id), $in->version, $fields));
    }
}
