<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository for `attendance.absence_requests`.
 */
final readonly class PgAbsenceRequestRepository implements AbsenceRequestRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findById(string $companyId, string $absenceId, bool $forUpdate = false): ?AbsenceRequest
    {
        $sql = 'SELECT id, company_id, employee_member_id, kind, t13_code,
                       lower(period) AS starts_on, upper(period) AS ends_on_exclusive,
                       status, reason, version
                FROM attendance.absence_requests
                WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->conn()->selectOne($sql, [$companyId, $absenceId]);

        return $row !== null ? self::hydrate($row) : null;
    }

    public function listForEmployeeInRange(
        string $companyId,
        string $employeeMemberId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array {
        $rows = $this->conn()->select(
            "SELECT id, company_id, employee_member_id, kind, t13_code,
                    lower(period) AS starts_on, upper(period) AS ends_on_exclusive,
                    status, reason, version
             FROM attendance.absence_requests
             WHERE company_id = ?::uuid
               AND employee_member_id = ?::uuid
               AND period && daterange(?::date, ?::date, '[]')
             ORDER BY lower(period) ASC, id ASC",
            [$companyId, $employeeMemberId, $fromDate->format('Y-m-d'), $toDate->format('Y-m-d')],
        );

        return array_map(self::hydrate(...), $rows);
    }

    public function listForCompanyInRange(
        string $companyId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array {
        $rows = $this->conn()->select(
            "SELECT id, company_id, employee_member_id, kind, t13_code,
                    lower(period) AS starts_on, upper(period) AS ends_on_exclusive,
                    status, reason, version
             FROM attendance.absence_requests
             WHERE company_id = ?::uuid
               AND period && daterange(?::date, ?::date, '[]')
             ORDER BY employee_member_id ASC, lower(period) ASC, id ASC",
            [$companyId, $fromDate->format('Y-m-d'), $toDate->format('Y-m-d')],
        );

        return array_map(self::hydrate(...), $rows);
    }

    public function save(AbsenceRequest $absence): AbsenceRequest
    {
        $range = sprintf('[%s,%s)', $absence->startsOn->format('Y-m-d'), $absence->endsOnExclusive->format('Y-m-d'));
        $this->conn()->statement(
            'INSERT INTO attendance.absence_requests (
                id, company_id, employee_member_id, kind, t13_code, period, status, reason, version
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::daterange, ?, ?, ?
             )
             ON CONFLICT (id) DO UPDATE SET
                status = EXCLUDED.status,
                reason = EXCLUDED.reason,
                version = attendance.absence_requests.version + 1',
            [
                $absence->id,
                $absence->companyId,
                $absence->employeeMemberId,
                $absence->kind,
                $absence->t13Code,
                $range,
                $absence->status,
                $absence->reason,
                $absence->version,
            ],
        );

        return $absence;
    }

    private static function hydrate(mixed $row): AbsenceRequest
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        $utc = new DateTimeZone('UTC');

        return new AbsenceRequest(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            employeeMemberId: (string) ($d['employee_member_id'] ?? ''),
            kind: (string) ($d['kind'] ?? 'vacation'),
            t13Code: (string) ($d['t13_code'] ?? 'ОТ/09'),
            startsOn: new DateTimeImmutable((string) ($d['starts_on'] ?? '2026-01-01'), $utc),
            endsOnExclusive: new DateTimeImmutable((string) ($d['ends_on_exclusive'] ?? '2026-01-02'), $utc),
            status: (string) ($d['status'] ?? 'requested'),
            reason: isset($d['reason']) && is_string($d['reason']) ? $d['reason'] : null,
            version: (int) ($d['version'] ?? 1),
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
