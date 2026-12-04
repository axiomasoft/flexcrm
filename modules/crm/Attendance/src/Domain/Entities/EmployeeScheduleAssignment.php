<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Entities;

use DateTimeImmutable;

/**
 * Schedule assignment (`attendance.employee_schedule_assignments`) protected against overlapping
 * effective `DATERANGE` periods via PostgreSQL 19 GiST EXCLUDE.
 */
final readonly class EmployeeScheduleAssignment
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $employeeMemberId,
        public string $scheduleId,
        public DateTimeImmutable $effectiveFrom,
        public DateTimeImmutable $effectiveUntilExclusive,
    ) {}

    #[\NoDiscard]
    public function toPgDateRange(): string
    {
        return sprintf(
            '[%s,%s)',
            $this->effectiveFrom->format('Y-m-d'),
            $this->effectiveUntilExclusive->format('Y-m-d'),
        );
    }
}
