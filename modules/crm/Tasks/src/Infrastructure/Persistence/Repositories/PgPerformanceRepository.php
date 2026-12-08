<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Domain\Kpi\PerformanceMetric;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class PgPerformanceRepository implements PerformanceRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function increment(object $db, string $company, string $user, string $day, PerformanceMetric $metric, int $amount): void
    {
        if (!$db instanceof ConnectionInterface) {
            throw new LogicException('Expected ConnectionInterface.');
        }
        $this->lockDay($db, $company, $day);
        $performance = TaskTable::UserPerformanceDaily->qualified($db);
        $column = $metric->value;
        $db->insert("INSERT INTO {$performance} AS current_stats (company_id, user_id, stat_date, $column)
            VALUES (?, ?, ?, ?) ON CONFLICT (company_id, user_id, stat_date)
            DO UPDATE SET $column = current_stats.$column + EXCLUDED.$column", [$company, $user, $day, $amount]);
    }

    public function reconcile(object $db, string $company, string $day): void
    {
        if (!$db instanceof ConnectionInterface) {
            throw new LogicException('Expected ConnectionInterface.');
        }
        $this->lockDay($db, $company, $day);
        $db->delete('DELETE FROM tasks.tsk_user_performance_daily WHERE company_id = ? AND stat_date = ?', [$company, $day]);
        $db->insert(<<<'SQL'
            WITH bounds AS (
                SELECT ?::uuid AS company, ?::date AS day
            ), day_window AS (
                SELECT company, day, day::timestamp AT TIME ZONE 'UTC' AS lo,
                    (day + 1)::timestamp AT TIME ZONE 'UTC' AS hi FROM bounds
            ), task_totals AS (
                SELECT t.assignee_id AS user_id,
                    count(*) FILTER (WHERE t.created_at >= w.lo AND t.created_at < w.hi) AS assigned,
                    sum((SELECT count(*) FROM unnest(t.submission_times) u(at) WHERE u.at >= w.lo AND u.at < w.hi)) AS submitted,
                    count(*) FILTER (WHERE t.completed_at >= w.lo AND t.completed_at < w.hi) AS completed,
                    count(*) FILTER (WHERE t.completed_at >= w.lo AND t.completed_at < w.hi AND t.completion_on_time) AS on_time,
                    count(*) FILTER (WHERE t.overdue_at >= w.lo AND t.overdue_at < w.hi) AS overdue,
                    sum((SELECT count(*) FROM unnest(t.rejection_times) u(at) WHERE u.at >= w.lo AND u.at < w.hi)) AS rework_reject
                FROM tasks.tsk_tasks t JOIN day_window w ON t.company_id = w.company
                GROUP BY t.assignee_id
            ), time_totals AS (
                SELECT l.user_id, sum(l.duration_seconds) AS logged_seconds
                FROM tasks.tsk_time_logs l JOIN day_window w ON l.company_id = w.company
                WHERE l.stopped_at >= w.lo AND l.stopped_at < w.hi GROUP BY l.user_id
            )
            INSERT INTO tasks.tsk_user_performance_daily
                (company_id, user_id, stat_date, assigned, submitted, completed, on_time, overdue, rework_reject, logged_seconds)
            SELECT w.company, coalesce(t.user_id, l.user_id), w.day, coalesce(t.assigned, 0), coalesce(t.submitted, 0),
                coalesce(t.completed, 0), coalesce(t.on_time, 0), coalesce(t.overdue, 0),
                coalesce(t.rework_reject, 0), coalesce(l.logged_seconds, 0)
            FROM task_totals t FULL JOIN time_totals l USING (user_id) CROSS JOIN day_window w
            WHERE coalesce(l.logged_seconds, 0) > 0
                OR coalesce(t.assigned, 0) + coalesce(t.submitted, 0) + coalesce(t.completed, 0)
                    + coalesce(t.overdue, 0) + coalesce(t.rework_reject, 0) > 0
            SQL, [$company, $day]);
    }

    public function performance(string $company, string $user, string $from, string $through): array
    {
        return $this->db->connection()->table('tasks.tsk_user_performance_daily')
            ->where('company_id', $company)->where('user_id', $user)->whereBetween('stat_date', [$from, $through])
            ->orderBy('stat_date')->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    private function lockDay(ConnectionInterface $db, string $company, string $day): void
    {
        // Reconciliation and incremental projection share the day lock and a fresh READ COMMITTED snapshot.
        if ($db->transactionLevel() < 1 || $db->selectOne('SHOW transaction_isolation', [], false)?->transaction_isolation !== 'read committed') {
            throw new LogicException('Task performance writes require a READ COMMITTED transaction.');
        }
        $db->selectOne('SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['tasks.kpi:'.$company.':'.$day], false);
    }
}
