<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\CreateTaskAction;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CreateTaskController
{
    public function __construct(private CreateTaskAction $createTask) {}

    /** @return array{id: string, version: int} */
    #[\NoDiscard]
    public function execute(CreateTaskInput $input, OperationContext $context): array
    {
        $fields = [
            'title' => $input->title,
            'description' => $input->description,
            'requires_acceptance' => $input->requiresAcceptance,
            'due_at' => $input->dueAt,
            'custom_data' => $input->customData,
        ];
        foreach ([
            'assignee_id' => $input->assigneeId,
            'project_id' => $input->projectId,
            'stage_id' => $input->stageId,
            'sprint_id' => $input->sprintId,
            'task_type_id' => $input->taskTypeId,
            'parent_task_id' => $input->parentTaskId,
            'department_id' => $input->departmentId,
        ] as $field => $id) {
            $fields[$field] = $id === null ? null : strtolower($id);
        }

        return $this->createTask->execute(array_filter(
            $fields,
            static fn (mixed $value, string $field): bool => $value !== null || in_array($field, $input->providedFields, true),
            ARRAY_FILTER_USE_BOTH,
        ));
    }
}
