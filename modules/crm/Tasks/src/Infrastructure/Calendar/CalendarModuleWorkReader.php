<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Calendar;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;

/**
 * Production calendar reader consuming `Calendar` module's `ResolveProductionCalendarRangeQuery`
 * (or container-bound exception resolver) without direct cross-schema SQL or `Attendance` coupling
 * (`ADR-N15`, `CF-18`, Depth 3 -> Depth 4).
 */
final readonly class CalendarModuleWorkReader implements WorkCalendarReader
{
    public const int DEFAULT_WORKDAY_MINUTES = 480;

    public const int PREHOLIDAY_WORKDAY_MINUTES = 420;

    /**
     * @param (Closure(string, string): ?int)|null $exceptionMinutesResolver `fn(string $companyId, string $ymd): ?int`
     * @param (Closure(string, DateTimeImmutable, DateTimeImmutable): array<string, int>)|object|null $calendarRangeQuery
     *     Optional `Calendar` `ResolveProductionCalendarRangeQuery` instance or callable returning `[ymd => workMinutes]`
     */
    public function __construct(
        private ?Closure $exceptionMinutesResolver = null,
        private mixed $calendarRangeQuery = null,
    ) {}

    public function workMinutesOnDate(string $companyId, DateTimeImmutable $date): int
    {
        $ymd = $date->format('Y-m-d');

        if ($this->calendarRangeQuery !== null) {
            $minutesFromCalendar = $this->resolveFromCalendarQuery($companyId, $date, $ymd);
            if ($minutesFromCalendar !== null) {
                return max(0, $minutesFromCalendar);
            }
        }

        if ($this->exceptionMinutesResolver !== null) {
            $override = ($this->exceptionMinutesResolver)($companyId, $ymd);
            if (is_int($override)) {
                return max(0, $override);
            }
        }

        $isoDayOfWeek = (int) $date->format('N');

        return $isoDayOfWeek >= 1 && $isoDayOfWeek <= 5
            ? self::DEFAULT_WORKDAY_MINUTES
            : 0;
    }

    public function isWorkingDay(string $companyId, DateTimeImmutable $date): bool
    {
        return $this->workMinutesOnDate($companyId, $date) > 0;
    }

    private function resolveFromCalendarQuery(string $companyId, DateTimeImmutable $date, string $ymd): ?int
    {
        if ($this->calendarRangeQuery instanceof Closure) {
            $range = ($this->calendarRangeQuery)($companyId, $date, $date);
            if (is_array($range) && isset($range[$ymd]) && (is_int($range[$ymd]) || is_numeric($range[$ymd]))) {
                return (int) $range[$ymd];
            }

            return null;
        }

        if (is_object($this->calendarRangeQuery)) {
            if (method_exists($this->calendarRangeQuery, 'workMinutesOnDate')) {
                $val = $this->calendarRangeQuery->workMinutesOnDate($companyId, $date);
                if (is_int($val) || is_numeric($val)) {
                    return (int) $val;
                }
            }

            if (method_exists($this->calendarRangeQuery, 'resolveRange')) {
                $range = $this->calendarRangeQuery->resolveRange($companyId, $date, $date);
                if (is_array($range) && isset($range[$ymd]) && (is_int($range[$ymd]) || is_numeric($range[$ymd]))) {
                    return (int) $range[$ymd];
                }
            }
        }

        return null;
    }
}
