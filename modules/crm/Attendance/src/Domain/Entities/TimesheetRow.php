<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Entities;

use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;

/**
 * Employee row in `attendance.timesheet_rows` carrying integer `WorkMinutes` and T-13 absence codes.
 */
final readonly class TimesheetRow
{
    /**
     * @param list<array{date: string, code: string, minutes: int}> $absenceCodes
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $periodId,
        public string $employeeMemberId,
        public string $employeeFullName,
        public string $employeePosition,
        public string $personnelNumber,
        public WorkMinutes $workedMinutes,
        public int $workedDays = 0,
        public array $absenceCodes = [],
    ) {}
}
