<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence;

use Illuminate\Database\ConnectionInterface;
use LogicException;

enum TaskTable: string
{
    case Tasks = 'tasks';
    case Templates = 'templates';
    case TemplateChildren = 'template_children';
    case TaskCoassignees = 'task_coassignees';
    case TaskWatchers = 'task_watchers';
    case Dependencies = 'dependencies';
    case Projects = 'projects';
    case RecurrenceRules = 'recurrence_rules';
    case ChecklistItems = 'checklist_items';
    case Timers = 'timers';
    case TimeLogs = 'time_logs';
    case UserPerformanceDaily = 'user_performance_daily';

    /** @return list<string> Canonical name followed by the pre-rename physical name. */
    public function names(): array
    {
        return [$this->value, 'tsk_'.$this->value];
    }

    /** Resolve on the admitted tenant connection. The SQL guard verifies FORCE RLS on the selected table. */
    public function qualified(ConnectionInterface $db): string
    {
        [$current, $previous] = $this->names();
        $name = $db->scalar(<<<'SQL'
            SELECT t.relname FROM pg_catalog.pg_class t
            JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
            WHERE n.nspname = 'tasks' AND t.relkind IN ('r', 'p') AND t.relname IN (?, ?)
            ORDER BY (t.relname = ?) DESC LIMIT 1
            SQL, [$current, $previous, $current], false);
        if ($name !== $current && $name !== $previous) {
            throw new LogicException('Missing physical Tasks table for '.$current.'.');
        }

        return 'tasks.'.$name;
    }
}
