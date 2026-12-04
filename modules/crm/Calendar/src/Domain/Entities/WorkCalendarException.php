<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

use DateTimeImmutable;

/**
 * Production calendar date override (`calendar.work_calendar_exceptions`).
 */
final readonly class WorkCalendarException
{
    public function __construct(
        public string $calendarId,
        public string $companyId,
        public DateTimeImmutable $exceptionOn,
        public string $dayKind,
        public int $workMinutes,
    ) {}
}
