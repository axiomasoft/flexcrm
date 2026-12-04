<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetPeriod;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetRow;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository for `attendance.timesheet_periods` and `attendance.timesheet_rows`.
 */
final readonly class PgTimesheetRepository implements TimesheetRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findOrCreatePeriod(string $companyId, DateTimeImmutable $periodMonth, bool $forUpdate = false): TimesheetPeriod
    {
        $monthStart = $periodMonth->format('Y-m-01');
        $this->conn()->statement(
            "INSERT INTO attendance.timesheet_periods (id, company_id, period_month, status)
             VALUES (?::uuid, ?::uuid, ?::date, 'open')
             ON CONFLICT (company_id, period_month) DO NOTHING",
            [UuidV7::generate(), $companyId, $monthStart],
        );

        $sql = 'SELECT * FROM attendance.timesheet_periods WHERE company_id = ?::uuid AND period_month = ?::date LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->conn()->selectOne($sql, [$companyId, $monthStart]);

        return self::hydratePeriod($row, $companyId, $monthStart);
    }

    public function listRowsForPeriod(string $companyId, string $periodId): array
    {
        $rows = $this->conn()->select(
            'SELECT * FROM attendance.timesheet_rows WHERE company_id = ?::uuid AND period_id = ?::uuid ORDER BY employee_member_id ASC',
            [$companyId, $periodId],
        );

        return array_map(self::hydrateRow(...), $rows);
    }

    public function findRowForEmployee(string $companyId, string $periodId, string $employeeMemberId): ?TimesheetRow
    {
        $row = $this->conn()->selectOne(
            'SELECT * FROM attendance.timesheet_rows WHERE company_id = ?::uuid AND period_id = ?::uuid AND employee_member_id = ?::uuid LIMIT 1',
            [$companyId, $periodId, $employeeMemberId],
        );

        return $row !== null ? self::hydrateRow($row) : null;
    }

    public function upsertRow(TimesheetRow $row): TimesheetRow
    {
        $this->conn()->statement(
            'INSERT INTO attendance.timesheet_rows (
                id, company_id, period_id, employee_member_id,
                employee_full_name, employee_position, personnel_number,
                worked_minutes, worked_days, absence_codes_json
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                ?, ?, ?,
                ?, ?, ?::jsonb
             )
             ON CONFLICT (period_id, employee_member_id) DO UPDATE SET
                employee_full_name = EXCLUDED.employee_full_name,
                employee_position = EXCLUDED.employee_position,
                personnel_number = EXCLUDED.personnel_number,
                worked_minutes = EXCLUDED.worked_minutes,
                worked_days = EXCLUDED.worked_days,
                absence_codes_json = EXCLUDED.absence_codes_json',
            [
                $row->id,
                $row->companyId,
                $row->periodId,
                $row->employeeMemberId,
                $row->employeeFullName,
                $row->employeePosition,
                $row->personnelNumber,
                $row->workedMinutes->minutes,
                $row->workedDays,
                json_encode($row->absenceCodes, JSON_THROW_ON_ERROR),
            ],
        );

        return $row;
    }

    public function lockPeriod(string $companyId, string $periodId, DateTimeImmutable $lockedAt): TimesheetPeriod
    {
        $this->conn()->statement(
            "UPDATE attendance.timesheet_periods
             SET status = 'locked', locked_at = ?::timestamptz
             WHERE company_id = ?::uuid AND id = ?::uuid",
            [$lockedAt->format(\DateTimeInterface::ATOM), $companyId, $periodId],
        );

        $row = $this->conn()->selectOne(
            'SELECT * FROM attendance.timesheet_periods WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $periodId],
        );

        return self::hydratePeriod($row, $companyId, $lockedAt->format('Y-m-01'));
    }

    public function markExported(string $companyId, string $periodId, string $t13NodeId): TimesheetPeriod
    {
        $this->conn()->statement(
            "UPDATE attendance.timesheet_periods
             SET status = 'exported_t13', t13_node_id = ?::uuid
             WHERE company_id = ?::uuid AND id = ?::uuid",
            [$t13NodeId, $companyId, $periodId],
        );

        $row = $this->conn()->selectOne(
            'SELECT * FROM attendance.timesheet_periods WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $periodId],
        );

        return self::hydratePeriod($row, $companyId, gmdate('Y-m-01'));
    }

    private static function hydratePeriod(mixed $row, string $companyId, string $fallbackMonth): TimesheetPeriod
    {
        $d = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : []);
        $utc = new DateTimeZone('UTC');

        return new TimesheetPeriod(
            id: (string) ($d['id'] ?? UuidV7::generate()),
            companyId: (string) ($d['company_id'] ?? $companyId),
            periodMonth: new DateTimeImmutable((string) ($d['period_month'] ?? $fallbackMonth), $utc),
            status: (string) ($d['status'] ?? 'open'),
            t13NodeId: isset($d['t13_node_id']) && is_string($d['t13_node_id']) ? $d['t13_node_id'] : null,
            lockedAt: isset($d['locked_at']) && is_string($d['locked_at']) ? new DateTimeImmutable($d['locked_at']) : null,
        );
    }

    private static function hydrateRow(mixed $row): TimesheetRow
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        /** @var list<array{date: string, code: string, minutes: int}> $codes */
        $codes = is_string($d['absence_codes_json'] ?? null)
            ? (json_decode($d['absence_codes_json'], true) ?: [])
            : (is_array($d['absence_codes_json'] ?? null) ? $d['absence_codes_json'] : []);

        return new TimesheetRow(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            periodId: (string) ($d['period_id'] ?? ''),
            employeeMemberId: (string) ($d['employee_member_id'] ?? ''),
            employeeFullName: (string) ($d['employee_full_name'] ?? 'Employee'),
            employeePosition: (string) ($d['employee_position'] ?? 'Staff'),
            personnelNumber: (string) ($d['personnel_number'] ?? '0001'),
            workedMinutes: WorkMinutes::fromInt((int) ($d['worked_minutes'] ?? 0)),
            workedDays: (int) ($d['worked_days'] ?? 0),
            absenceCodes: $codes,
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
