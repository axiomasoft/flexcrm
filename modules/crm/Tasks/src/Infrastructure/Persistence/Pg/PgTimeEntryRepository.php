<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Tasks\Domain\Contracts\TimeEntryRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TimeEntry;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository recording task time entries strictly in whole integer seconds.
 */
final readonly class PgTimeEntryRepository implements TimeEntryRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function recordEntry(TimeEntry $entry): TimeEntry
    {
        $conn = $this->connection();
        $utc = new DateTimeZone('UTC');
        $stopped = ($entry->stoppedAt ?? new DateTimeImmutable('now', $utc))->setTimezone($utc);
        $started = ($entry->startedAt ?? $stopped->modify('-'.$entry->durationSeconds->seconds.' seconds'))->setTimezone($utc);

        $row = $conn->selectOne(
            'INSERT INTO tasks.tsk_time_logs (
                id, company_id, task_id, user_id, timer_id,
                started_at, stopped_at, duration_seconds, source
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, NULL,
                ?::timestamptz, ?::timestamptz, ?, ?
             ) RETURNING *',
            [
                $entry->id,
                $entry->companyId,
                $entry->taskId,
                $entry->userId,
                $started->format(DateTimeImmutable::ATOM),
                $stopped->format(DateTimeImmutable::ATOM),
                $entry->durationSeconds->seconds,
                $entry->source,
            ],
            false,
        );

        $conn->statement(
            'UPDATE tasks.tsk_tasks
             SET logged_seconds = logged_seconds + ?,
                 updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL',
            [$entry->durationSeconds->seconds, $entry->companyId, $entry->taskId],
        );

        $conn->statement(
            'INSERT INTO tasks.tsk_user_performance_daily (company_id, user_id, stat_date, logged_seconds)
             VALUES (?::uuid, ?::uuid, ?::date, ?)
             ON CONFLICT (company_id, user_id, stat_date)
             DO UPDATE SET logged_seconds = tasks.tsk_user_performance_daily.logged_seconds + EXCLUDED.logged_seconds',
            [$entry->companyId, $entry->userId, $entry->loggedOn, $entry->durationSeconds->seconds],
        );

        return $row !== null ? $this->hydrate($row) : $entry;
    }

    public function listByTask(string $companyId, string $taskId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM tasks.tsk_time_logs
             WHERE company_id = ?::uuid AND task_id = ?::uuid
             ORDER BY stopped_at DESC, id DESC',
            [$companyId, $taskId],
        );

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = $this->hydrate($row);
        }

        return $entries;
    }

    private function hydrate(mixed $row): TimeEntry
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        $stoppedAt = isset($data['stopped_at']) && is_string($data['stopped_at'])
            ? new DateTimeImmutable($data['stopped_at'])
            : null;

        return new TimeEntry(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            taskId: (string) ($data['task_id'] ?? ''),
            userId: (string) ($data['user_id'] ?? ''),
            durationSeconds: DurationSeconds::fromInt((int) ($data['duration_seconds'] ?? 0)),
            loggedOn: (string) ($data['logged_on'] ?? ($stoppedAt?->format('Y-m-d') ?? gmdate('Y-m-d'))),
            source: (string) ($data['source'] ?? 'manual'),
            startedAt: isset($data['started_at']) && is_string($data['started_at'])
                ? new DateTimeImmutable($data['started_at'])
                : null,
            stoppedAt: $stoppedAt,
            note: isset($data['note']) && is_string($data['note']) ? $data['note'] : null,
            createdAt: isset($data['created_at']) && is_string($data['created_at'])
                ? new DateTimeImmutable($data['created_at'])
                : null,
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
