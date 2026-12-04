<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Attendance\Domain\Entities\EmployeeScheduleAssignment;

/**
 * Pure role contract for PG 19 GiST-protected `attendance.employee_schedule_assignments`.
 */
interface ScheduleAssignmentRepository
{
    #[\NoDiscard]
    public function assign(EmployeeScheduleAssignment $assignment): EmployeeScheduleAssignment;

    #[\NoDiscard]
    public function findActiveForEmployeeOnDate(
        string $companyId,
        string $employeeMemberId,
        DateTimeImmutable $date,
    ): ?EmployeeScheduleAssignment;
}
