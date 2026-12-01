<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Template;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final class RussianProductionCalendar2026 implements BusinessCalendarContract
{
    // Five-day working week, federal holidays and transfers under Decree 1466.
    private const array HOLIDAYS = [
        '01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08', '01-09',
        '02-23', '03-08', '03-09', '05-01', '05-09', '05-11', '06-12', '11-04', '12-31',
    ];

    public function isBusinessDay(DateTimeImmutable $day): bool
    {
        if ($day->format('Y') !== '2026') {
            throw TaskRuleViolation::invalidInput('The business calendar does not cover the requested date.', 'tsk_business_calendar_unavailable');
        }

        return (int) $day->format('N') <= 5 && !in_array($day->format('m-d'), self::HOLIDAYS, true);
    }
}
