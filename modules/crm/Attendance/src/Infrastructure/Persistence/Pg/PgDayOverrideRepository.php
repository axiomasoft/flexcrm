<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository for `attendance.day_overrides`.
 */
final readonly class PgDayOverrideRepository implements DayOverrideRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function listForEmployeeInRange(
        string $companyId,
        string $employeeMemberId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array {
        $rows = $this->conn()->select(
            'SELECT * FROM attendance.day_overrides
             WHERE company_id = ?::uuid
               AND employee_member_id = ?::uuid
               AND work_date >= ?::date
               AND work_date <= ?::date
             ORDER BY work_date ASC',
            [$companyId, $employeeMemberId, $fromDate->format('Y-m-d'), $toDate->format('Y-m-d')],
        );

        $utc = new DateTimeZone('UTC');
        $out = [];
        foreach ($rows as $row) {
            $d = $row instanceof stdClass ? (array) $row : (array) $row;
            $out[] = new DayOverride(
                id: (string) ($d['id'] ?? ''),
                companyId: (string) ($d['company_id'] ?? $companyId),
                employeeMemberId: (string) ($d['employee_member_id'] ?? $employeeMemberId),
                workDate: new DateTimeImmutable((string) ($d['work_date'] ?? '2026-01-01'), $utc),
                t13Code: (string) ($d['t13_code'] ?? 'Я/01'),
                workedMinutes: WorkMinutes::fromInt((int) ($d['worked_minutes'] ?? 0)),
                note: isset($d['note']) && is_string($d['note']) ? $d['note'] : null,
            );
        }

        return $out;
    }

    public function upsert(DayOverride $override): DayOverride
    {
        $this->conn()->statement(
            'INSERT INTO attendance.day_overrides (
                id, company_id, employee_member_id, work_date, t13_code, worked_minutes, note
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::date, ?, ?, ?
             )
             ON CONFLICT (company_id, employee_member_id, work_date) DO UPDATE SET
                t13_code = EXCLUDED.t13_code,
                worked_minutes = EXCLUDED.worked_minutes,
                note = EXCLUDED.note',
            [
                $override->id,
                $override->companyId,
                $override->employeeMemberId,
                $override->workDate->format('Y-m-d'),
                $override->t13Code,
                $override->workedMinutes->minutes,
                $override->note,
            ],
        );

        return $override;
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
