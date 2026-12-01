<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Project;

enum PlanningResource: string
{
    case Project = 'projects';
    case Stage = 'stages';
    case Sprint = 'sprints';
    case TaskType = 'task-types';

    public function table(): string
    {
        return 'tasks.tsk_'.str_replace('-', '_', $this->value);
    }

    /** @return list<string> */
    public function fields(): array
    {
        return match ($this) {
            self::Project => ['code', 'name', 'description', 'owner_id', 'department_id', 'group_id', 'default_task_type_id', 'auto_schedule_dag', 'status'],
            self::Stage => ['project_id', 'task_type_id', 'name', 'auto_status', 'required_field_keys', 'sort_order', 'wip_limit'],
            self::Sprint => ['project_id', 'name', 'goal', 'status', 'starts_at', 'ends_at'],
            self::TaskType => ['slug', 'parent_type_id', 'requires_acceptance', 'is_archived'],
        };
    }

    public function belongsToProject(): bool
    {
        return $this === self::Stage || $this === self::Sprint;
    }
}
