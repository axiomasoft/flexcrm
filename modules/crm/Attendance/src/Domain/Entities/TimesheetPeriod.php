<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Entities;

use DateTimeImmutable;

/**
 * Monthly timesheet accounting period (`attendance.timesheet_periods`) locked and exported to PDF/A-2b T-13.
 */
final readonly class TimesheetPeriod
{
    public function __construct(
        public string $id,
        public string $companyId,
        public DateTimeImmutable $periodMonth,
        public string $status = 'open',
        public ?string $t13NodeId = null,
        public ?DateTimeImmutable $lockedAt = null,
    ) {}
}
