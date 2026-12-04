<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

/**
 * Production work calendar owned exclusively by `Calendar` (`calendar.work_calendars`, e.g. `RU_FEDERAL`).
 */
final readonly class WorkCalendar
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $calendarCode,
        public string $title,
        public int $standardWeekMinutes = 2400,
        public string $timezone = 'Europe/Moscow',
    ) {}
}
