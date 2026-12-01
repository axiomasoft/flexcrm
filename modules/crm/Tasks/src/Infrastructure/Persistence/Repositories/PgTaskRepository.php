<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewRowScope;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class PgTaskRepository implements TaskRepository
{
    public const array READABLE = [
        'id', 'project_id', 'stage_id', 'sprint_id', 'task_type_id', 'parent_task_id', 'title', 'description',
        'assignee_id', 'author_id', 'department_id', 'due_at', 'requires_acceptance', 'custom_data',
        'status', 'version', 'rework_count', 'started_at', 'submitted_at', 'completed_at',
    ];

    private const array EDITABLE = [
        'project_id', 'stage_id', 'sprint_id', 'task_type_id', 'parent_task_id', 'title', 'description',
        'department_id', 'due_at', 'requires_acceptance', 'custom_data',
    ];

    public function __construct(private ScopedDatabasePort $db, private SavedViewRowScope $rowScope = new SavedViewRowScope()) {}

    public function find(string $company, string $id, bool $lock = false): TaskSnapshot
    {
        $query = $this->task($company, $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null) {
            throw new WireError('tsk_task_not_found', 404, 'Task not found.');
        }
        $db = $this->db->connection();
        $coassignees = $db->table('tasks.tsk_task_coassignees')->where('company_id', $company)
            ->where('task_id', $id)->orderBy('user_id')->pluck('user_id')->all();
        $group = $row->project_id === null ? null : $db->table('tasks.tsk_projects')
            ->where('company_id', $company)->where('id', $row->project_id)->value('group_id');

        return new TaskSnapshot(
            $row->id, $row->company_id, $row->author_id, $row->assignee_id, $row->status,
            (bool) $row->requires_acceptance, (int) $row->version,
            $row->due_at === null ? null : new DateTimeImmutable($row->due_at),
            $row->overdue_at === null ? null : new DateTimeImmutable($row->overdue_at),
            $row->department_id, $row->project_id, $row->stage_id, $coassignees, $group,
        );
    }

    public function applyTransition(TaskSnapshot $task, TaskTransition $action, string $target, DateTimeImmutable $at, ?string $reason): int
    {
        $db = $this->db->connection();
        $instant = $at->format('Y-m-d H:i:s.uP');
        $changes = match ($action) {
            TaskTransition::Start => ['started_at' => $instant],
            TaskTransition::Submit => ['submitted_at' => $instant],
            TaskTransition::Reject => ['rework_count' => $db->raw('rework_count + 1'), 'reject_reason' => $reason],
            TaskTransition::Accept, TaskTransition::Complete => [
                'completed_at' => $instant,
                'completion_on_time' => $task->dueAt !== null && $at <= $task->dueAt,
                'overdue_at' => $task->overdueAt?->format('Y-m-d H:i:s.uP')
                    ?? ($task->dueAt !== null && $at > $task->dueAt ? $instant : null),
            ],
            default => [],
        };
        $changes += ['status' => $target, 'version' => $task->version + 1];
        $query = $this->task($task->companyId, $task->id)->where('version', $task->version);
        if ($query->update($changes) !== 1) {
            throw new WireError('stale_version', 409, 'The task changed. Refresh and retry.');
        }
        $history = match ($action) {
            TaskTransition::Submit => 'submission_times',
            TaskTransition::Reject => 'rejection_times',
            default => null,
        };
        if ($history !== null) {
            $db->update("UPDATE tasks.tsk_tasks SET $history = array_append($history, ?::timestamptz)
                WHERE company_id = ? AND id = ?", [$instant, $task->companyId, $task->id]);
        }

        return $task->version + 1;
    }

    public function create(string $company, string $author, array $fields, DateTimeImmutable $at): TaskSnapshot
    {
        $fields = self::prepareFields($fields, [...self::EDITABLE, 'assignee_id']);
        if (!array_key_exists('requires_acceptance', $fields) && isset($fields['task_type_id'])) {
            $fields['requires_acceptance'] = $this->db->connection()->table('tasks.tsk_task_types')
                ->where('company_id', $company)->where('id', $fields['task_type_id'])->value('requires_acceptance') ?? false;
        }
        $id = UuidV7::generate();
        $this->db->connection()->table('tasks.tsk_tasks')->insert([
            'id' => $id, 'company_id' => $company, 'author_id' => $author, 'created_at' => $at->format('Y-m-d H:i:s.uP'),
        ] + $fields);

        return $this->find($company, $id);
    }

    public function details(string $company, string $id): array
    {
        $row = $this->task($company, $id)->first(self::READABLE);
        if ($row === null) {
            throw new WireError('tsk_task_not_found', 404, 'Task not found.');
        }
        return self::detailsRow($row);
    }

    public function update(TaskSnapshot $task, array $fields): TaskSnapshot
    {
        $this->task($task->companyId, $task->id)->update([
            'version' => $task->version + 1,
        ] + self::prepareFields($fields, self::EDITABLE));

        return $this->find($task->companyId, $task->id);
    }

    public function delete(TaskSnapshot $task): int
    {
        $db = $this->db->connection();
        if ($db->table('tasks.tsk_timers')->where('company_id', $task->companyId)
            ->where('task_id', $task->id)->whereNull('stopped_at')->exists()) {
            throw new WireError('tsk_active_timer', 409, 'Stop active timers before deleting this task.');
        }
        $version = $task->version + 1;
        $this->task($task->companyId, $task->id)->update(['deleted_at' => $db->raw('pg_catalog.clock_timestamp()'), 'version' => $version]);

        return $version;
    }

    public function page(PreparedAuthorization $grant, SavedViewVisibility $visibility, ?string $after): array
    {
        $bindings = [];
        $predicate = $this->rowScope->predicate(SavedViewTarget::Task, $grant, $visibility, $bindings);
        $query = $this->db->connection()->table('tasks.tsk_tasks AS r')->where('r.company_id', $grant->companyId)
            ->whereNull('r.deleted_at')->whereRaw($predicate, $bindings)->orderBy('r.id')->limit(100);
        if ($after !== null) {
            $query->where('r.id', '>', $after);
        }

        return $query->get(self::READABLE)->map(self::detailsRow(...))->all();
    }

    public function nextEventSequence(object $db, string $company, string $id): int
    {
        if (!$db instanceof ConnectionInterface) {
            throw new LogicException('Expected ConnectionInterface.');
        }
        $row = $db->selectOne('UPDATE tasks.tsk_tasks SET event_sequence = event_sequence + 1
            WHERE company_id = ? AND id = ? RETURNING event_sequence', [$company, $id], false);
        if ($row === null) {
            throw new LogicException('Cannot order an event for a missing task.');
        }

        return (int) $row->event_sequence;
    }

    private function task(string $company, string $id): Builder
    {
        return $this->db->connection()->table('tasks.tsk_tasks')->where('company_id', $company)->where('id', $id)->whereNull('deleted_at');
    }

    private static function detailsRow(object $row): array
    {
        $row->custom_data = json_decode($row->custom_data, true, 32, JSON_THROW_ON_ERROR);

        return (array) $row;
    }

    private static function prepareFields(array $fields, array $allowed): array
    {
        $fields = array_intersect_key($fields, array_flip($allowed));
        if (array_key_exists('custom_data', $fields)) {
            $fields['custom_data'] = json_encode((object) $fields['custom_data'], JSON_THROW_ON_ERROR);
        }

        return $fields;
    }
}
