<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use DateTimeImmutable;

/**
 * Pure role contract for reading RF production calendar working days and shortened
 * pre-holiday hours (`-1h` = 420 min) from `Calendar` (Depth 3 -> Depth 4, zero `Attendance` coupling).
 */
interface WorkCalendarReader
{
    /**
     * Returns working-minute capacity for the calendar date:
     * 0 on weekends/holidays, 420 on shortened pre-holiday (`-1h`), 480 on standard workday.
     */
    #[\NoDiscard]
    public function workMinutesOnDate(string $companyId, DateTimeImmutable $date): int;

    #[\NoDiscard]
    public function isWorkingDay(string $companyId, DateTimeImmutable $date): bool;
}
