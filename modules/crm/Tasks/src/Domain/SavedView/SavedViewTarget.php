<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\SavedView;

enum SavedViewTarget: string
{
    case Task = 'task';
    case ProcessRecord = 'sp_record';

    public function table(): string
    {
        return match ($this) {
            self::Task => 'tasks.tsk_tasks',
            self::ProcessRecord => 'tasks.proc_entity_records',
        };
    }

    public function scopeColumn(): string
    {
        return match ($this) {
            self::Task => 'task_type_id',
            self::ProcessRecord => 'entity_def_id',
        };
    }

    /** @return array<string, string> */
    public function fields(): array
    {
        return match ($this) {
            self::Task => ['title' => 'text', 'status' => 'text', 'priority' => 'numeric', 'due_at' => 'timestamptz',
                'assignee_id' => 'uuid', 'author_id' => 'uuid', 'department_id' => 'uuid', 'completed_at' => 'timestamptz'],
            self::ProcessRecord => ['title' => 'text', 'stage_id' => 'uuid', 'owner_id' => 'uuid',
                'department_id' => 'uuid', 'archived_at' => 'timestamptz'],
        };
    }
}
