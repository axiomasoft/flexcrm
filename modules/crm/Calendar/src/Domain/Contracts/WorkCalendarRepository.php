<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\Entities\WorkCalendar;
use FlexCrm\Modules\Calendar\Domain\Entities\WorkCalendarException;

/**
 * Pure role contract for `calendar.work_calendars` and `calendar.work_calendar_exceptions` (`RU_FEDERAL`).
 */
interface WorkCalendarRepository
{
    #[\NoDiscard]
    public function findByCode(string $companyId, string $calendarCode = 'RU_FEDERAL'): ?WorkCalendar;

    /**
     * @return list<WorkCalendarException>
     */
    #[\NoDiscard]
    public function listExceptionsInRange(
        string $companyId,
        string $calendarCode,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array;

    /**
     * @param list<WorkCalendarException> $exceptions
     */
    public function upsertExceptions(string $companyId, string $calendarCode, array $exceptions): int;
}
