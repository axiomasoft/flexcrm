<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use DateTimeImmutable;

/**
 * Pure role contract for reading work-calendar schedules & holiday/short-day exceptions
 * owned by `Calendar` (`calendar.work_calendars`, `ADR-N15`, `CF-18`) without direct cross-schema SQL.
 */
interface WorkCalendarReader
{
    #[\NoDiscard]
    public function addWorkMinutes(DateTimeImmutable $anchor, int $workMinutes, string $companyId): DateTimeImmutable;

    #[\NoDiscard]
    public function isWorkingDay(DateTimeImmutable $date, string $companyId): bool;
}
