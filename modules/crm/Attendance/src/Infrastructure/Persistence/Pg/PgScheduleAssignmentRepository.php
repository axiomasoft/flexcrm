<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Domain\Contracts\ScheduleAssignmentRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\EmployeeScheduleAssignment;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;
use stdClass;
use Throwable;

/**
 * PostgreSQL 19 repository for `attendance.employee_schedule_assignments`.
 * Translates GiST `EXCLUDE` SQLSTATE `23P01` on `DATERANGE` into `409 attendance.schedule_overlap`.
 */
final readonly class PgScheduleAssignmentRepository implements ScheduleAssignmentRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function assign(EmployeeScheduleAssignment $assignment): EmployeeScheduleAssignment
    {
        try {
            $this->conn()->statement(
                'INSERT INTO attendance.employee_schedule_assignments (
                    id, company_id, employee_member_id, schedule_id, effective_period
                 ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::daterange
                 )',
                [
                    $assignment->id,
                    $assignment->companyId,
                    $assignment->employeeMemberId,
                    $assignment->scheduleId,
                    $assignment->toPgDateRange(),
                ],
            );
        } catch (Throwable $error) {
            if (self::isExclusionViolation($error)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'attendance.schedule_overlap',
                    detail: sprintf(
                        'Employee "%s" already has an overlapping schedule assignment in %s.',
                        $assignment->employeeMemberId,
                        $assignment->toPgDateRange(),
                    ),
                    httpStatusOverride: 409,
                );
            }

            throw $error;
        }

        return $assignment;
    }

    public function findActiveForEmployeeOnDate(
        string $companyId,
        string $employeeMemberId,
        DateTimeImmutable $date,
    ): ?EmployeeScheduleAssignment {
        $row = $this->conn()->selectOne(
            'SELECT id, company_id, employee_member_id, schedule_id,
                    lower(effective_period) AS effective_from,
                    upper(effective_period) AS effective_until_exclusive
             FROM attendance.employee_schedule_assignments
             WHERE company_id = ?::uuid
               AND employee_member_id = ?::uuid
               AND effective_period @> ?::date
             LIMIT 1',
            [$companyId, $employeeMemberId, $date->format('Y-m-d')],
        );

        if ($row === null) {
            return null;
        }

        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        $utc = new DateTimeZone('UTC');

        return new EmployeeScheduleAssignment(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? $companyId),
            employeeMemberId: (string) ($d['employee_member_id'] ?? $employeeMemberId),
            scheduleId: (string) ($d['schedule_id'] ?? ''),
            effectiveFrom: new DateTimeImmutable((string) ($d['effective_from'] ?? $date->format('Y-m-d')), $utc),
            effectiveUntilExclusive: new DateTimeImmutable((string) ($d['effective_until_exclusive'] ?? $date->modify('+1 day')->format('Y-m-d')), $utc),
        );
    }

    private static function isExclusionViolation(Throwable $error): bool
    {
        if ($error instanceof QueryException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if ($sqlState === '23P01') {
                return true;
            }
            $prev = $error->getPrevious();
            if ($prev !== null && self::isExclusionViolation($prev)) {
                return true;
            }
        }

        if ($error instanceof PDOException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if ($sqlState === '23P01') {
                return true;
            }
        }

        return $error->getCode() === '23P01' || str_contains($error->getMessage(), '23P01');
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
