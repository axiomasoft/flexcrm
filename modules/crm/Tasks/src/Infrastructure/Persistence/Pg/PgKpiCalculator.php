<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Tasks\Domain\Contracts\KpiCalculator;
use FlexCrm\Modules\Tasks\Domain\Entities\MemberKpiReport;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 KPI aggregator computing planned vs logged integer seconds and delivery ratios.
 */
final readonly class PgKpiCalculator implements KpiCalculator
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function computeForMember(
        string $companyId,
        string $memberId,
        string $fromDate,
        string $throughDate,
    ): MemberKpiReport {
        $conn = $this->connection();

        $perfRow = $conn->selectOne(
            'SELECT
                COALESCE(SUM(assigned), 0)::bigint AS assigned_count,
                COALESCE(SUM(submitted), 0)::bigint AS submitted_count,
                COALESCE(SUM(completed), 0)::bigint AS completed_count,
                COALESCE(SUM(on_time), 0)::bigint AS on_time_count,
                COALESCE(SUM(overdue), 0)::bigint AS overdue_count,
                COALESCE(SUM(rework_reject), 0)::bigint AS rework_count,
                COALESCE(SUM(logged_seconds), 0)::bigint AS logged_seconds
             FROM tasks.tsk_user_performance_daily
             WHERE company_id = ?::uuid
               AND user_id = ?::uuid
               AND stat_date BETWEEN ?::date AND ?::date',
            [$companyId, $memberId, $fromDate, $throughDate],
        );

        $planRow = $conn->selectOne(
            'SELECT COALESCE(SUM(COALESCE(estimated_seconds, COALESCE(estimated_minutes, 0) * 60)), 0)::bigint AS planned_seconds
             FROM tasks.tsk_tasks
             WHERE company_id = ?::uuid
               AND assignee_id = ?::uuid
               AND deleted_at IS NULL
               AND created_at >= (?::date)::timestamp AT TIME ZONE \'UTC\'
               AND created_at < ((?::date + 1))::timestamp AT TIME ZONE \'UTC\'',
            [$companyId, $memberId, $fromDate, $throughDate],
        );

        $perf = $perfRow instanceof stdClass ? (array) $perfRow : (is_array($perfRow) ? $perfRow : []);
        $plan = $planRow instanceof stdClass ? (array) $planRow : (is_array($planRow) ? $planRow : []);

        return new MemberKpiReport(
            companyId: $companyId,
            memberId: $memberId,
            periodFrom: $fromDate,
            periodThrough: $throughDate,
            assignedCount: max(0, (int) ($perf['assigned_count'] ?? 0)),
            submittedCount: max(0, (int) ($perf['submitted_count'] ?? 0)),
            completedCount: max(0, (int) ($perf['completed_count'] ?? 0)),
            onTimeCount: max(0, (int) ($perf['on_time_count'] ?? 0)),
            overdueCount: max(0, (int) ($perf['overdue_count'] ?? 0)),
            reworkCount: max(0, (int) ($perf['rework_count'] ?? 0)),
            plannedSeconds: DurationSeconds::fromInt(max(0, (int) ($plan['planned_seconds'] ?? 0))),
            loggedSeconds: DurationSeconds::fromInt(max(0, (int) ($perf['logged_seconds'] ?? 0))),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
