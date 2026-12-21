<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;
use FlexCrm\Modules\Tasks\Domain\Recurrence\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;

final class PgRecurrenceRepository implements RecurrenceRepository
{
    public function create(ConnectionInterface $db, string $company, string $actor, array $fields): string
    {
        return $this->rules($db, $company)->insertGetId(['company_id' => $company, 'author_id' => $actor] + $fields);
    }

    public function find(ConnectionInterface $db, string $company, string $id, bool $lock = false): ?RecurrenceRule
    {
        $query = $this->rules($db, $company)->where('id', $id);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null) {
            return null;
        }

        return new RecurrenceRule(
            $row->id, $row->company_id, $row->author_id, $row->project_id, $row->task_type_id,
            $row->title, $row->description,
            new FloatingRecurrence($row->rfc5545_rrule, $row->tz_name, $row->wall_time, $row->anchor_local_date, $row->until_local_date),
            $row->catchup_policy, $row->status, (int) $row->rule_version, (int) $row->window_days,
            $row->materialized_until === null ? null : FloatingRecurrence::date($row->materialized_until),
        );
    }

    public function insertOccurrence(ConnectionInterface $db, RecurrenceRule $rule, string $key, DateTimeImmutable $dueAt): array
    {
        $due = $dueAt->format('Y-m-d H:i:s.uP');
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO tasks.tsk_tasks (company_id, project_id, task_type_id, recurrence_rule_id, occurrence_key,
                title, description, author_id, assignee_id, planned_start_at, due_at, requires_acceptance)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE((
                SELECT requires_acceptance FROM tasks.tsk_task_types WHERE company_id = ? AND id = ?
            ), false))
            ON CONFLICT (company_id, recurrence_rule_id, occurrence_key) WHERE recurrence_rule_id IS NOT NULL
            DO SELECT
            RETURNING id, (OLD.id IS NULL) AS was_inserted
            SQL, [
                $rule->companyId, $rule->projectId, $rule->taskTypeId, $rule->id, $key, $rule->title, $rule->description,
                $rule->authorId, $rule->authorId, $due, $due, $rule->companyId, $rule->taskTypeId,
            ], useReadPdo: false);
        if (!is_string($row->id ?? null) || !is_bool($row->was_inserted ?? null)) {
            throw new LogicException('Recurrence insertion did not return a valid PostgreSQL receipt.');
        }

        return ['id' => $row->id, 'was_inserted' => $row->was_inserted];
    }

    public function update(ConnectionInterface $db, RecurrenceRule $rule, array $changes): void
    {
        $this->rules($db, $rule->companyId)->where('id', $rule->id)->increment('rule_version', 1, $changes);
        $template = array_intersect_key($changes, ['title' => true, 'description' => true]);
        if ($template === []) {
            return;
        }
        $db->table('tasks.tsk_tasks')->where('company_id', $rule->companyId)->where('recurrence_rule_id', $rule->id)
            ->where('status', 'open')->where('recurrence_detached', false)->whereNull('deleted_at')
            ->whereNull('started_at')->whereNull('completed_at')->whereRaw('due_at > pg_catalog.statement_timestamp()')
            ->increment('version', 1, $template);
    }

    /**
     * Detach a single existing non-completed occurrence by its occurrence_key.
     * Completed and already-detached occurrences are preserved untouched.
     *
     * @param array<string, mixed> $changes
     */
    public function detachOccurrence(ConnectionInterface $db, RecurrenceRule $rule, string $occurrenceKey, array $changes): int
    {
        $template = array_intersect_key($changes, ['title' => true, 'description' => true]);

        return $db->table('tasks.tsk_tasks')
            ->where('company_id', $rule->companyId)
            ->where('recurrence_rule_id', $rule->id)
            ->where('occurrence_key', $occurrenceKey)
            ->whereNull('deleted_at')
            ->whereNull('completed_at')
            ->where('recurrence_detached', false)
            ->increment('version', 1, ['recurrence_detached' => true] + $template);
    }

    public function advance(ConnectionInterface $db, RecurrenceRule $rule, DateTimeImmutable $through): void
    {
        $this->rules($db, $rule->companyId)->where('id', $rule->id)
            ->update(['materialized_until' => $through->format('Y-m-d')]);
    }

    public function schedule(ConnectionInterface $db, string $company, WakeupSchedule $wakeup): string
    {
        $due = $wakeup->dueAt->format('Y-m-d H:i:s.uP');
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb)
            ON CONFLICT (company_id, wakeup_type, dedupe_key) WHERE status IN ('pending', 'leased')
            DO SELECT
            RETURNING id
            SQL, [
                $company, $wakeup->type->value, $wakeup->dedupeKey, $wakeup->entityType, $wakeup->entityId,
                $due, $due, json_encode($wakeup->payload, JSON_THROW_ON_ERROR),
            ], useReadPdo: false);

        return $row->id ?? throw new LogicException('Recurrence scheduling did not return a wakeup ID.');
    }

    private function rules(ConnectionInterface $db, string $company): Builder
    {
        return $db->table('tasks.tsk_recurrence_rules')->where('company_id', $company);
    }
}
