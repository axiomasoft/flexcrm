<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Services;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskInput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use Illuminate\Support\Str;

final class TaskInputMapper
{
    /** @return array<string, mixed> */
    public static function fields(CreateTaskInput|UpdateTaskInput $input): array
    {
        $fields = [
            'title' => $input->title,
            'description' => $input->description,
            'requires_acceptance' => $input->requiresAcceptance,
            'due_at' => $input->dueAt,
            'custom_data' => $input->customData,
        ];
        $ids = [
            'project_id' => $input->projectId,
            'stage_id' => $input->stageId,
            'sprint_id' => $input->sprintId,
            'task_type_id' => $input->taskTypeId,
            'parent_task_id' => $input->parentTaskId,
            'department_id' => $input->departmentId,
        ];
        if ($input instanceof CreateTaskInput) {
            $ids['assignee_id'] = $input->assigneeId;
        }
        foreach ($ids as $field => $id) {
            $fields[$field] = $id === null ? null : strtolower($id);
        }

        $provided = array_map(Str::snake(...), $input->providedFields);
        if ($input instanceof UpdateTaskInput) {
            return PlanningInputMapper::collectProvided([], $fields, $provided, requireAny: true);
        }

        return array_filter(
            $fields,
            static fn (mixed $value, string $field): bool => $value !== null || in_array($field, $provided, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
