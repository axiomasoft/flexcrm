<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Calendar;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Production calendar reader consuming `Calendar`-owned `calendar.work_calendars`
 * and `calendar.work_calendar_exceptions` (Depth 3 -> Depth 4, zero `Attendance` coupling).
 */
final readonly class CalendarModuleWorkReader implements WorkCalendarReader
{
    public const int DEFAULT_WORKDAY_MINUTES = 480;

    public const int PREHOLIDAY_WORKDAY_MINUTES = 420;

    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $db
     * @param (Closure(string, string): ?int)|null $exceptionMinutesResolver `fn(string $companyId, string $ymd): ?int`
     */
    public function __construct(
        private mixed $db = null,
        private ?Closure $exceptionMinutesResolver = null,
    ) {}

    public function workMinutesOnDate(string $companyId, DateTimeImmutable $date): int
    {
        $ymd = $date->format('Y-m-d');

        if ($this->exceptionMinutesResolver !== null) {
            $override = ($this->exceptionMinutesResolver)($companyId, $ymd);
            if (is_int($override)) {
                return max(0, $override);
            }
        }

        $conn = $this->resolveConnection();
        if ($conn !== null) {
            $row = $conn->selectOne(
                'SELECT e.work_minutes
                 FROM calendar.work_calendar_exceptions e
                 JOIN calendar.work_calendars c ON c.id = e.calendar_id AND c.company_id = e.company_id
                 WHERE e.company_id = ?::uuid AND e.exception_on = ?::date
                 ORDER BY c.calendar_code ASC
                 LIMIT 1',
                [$companyId, $ymd],
            );

            $minutes = match (true) {
                is_array($row) => $row['work_minutes'] ?? null,
                $row instanceof stdClass => $row->work_minutes ?? null,
                default => null,
            };
            if (is_int($minutes) || is_numeric($minutes)) {
                return max(0, (int) $minutes);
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

    private function resolveConnection(): ?ConnectionInterface
    {
        if ($this->db instanceof ConnectionInterface) {
            return $this->db;
        }

        if ($this->db instanceof Closure) {
            $resolved = ($this->db)();

            return $resolved instanceof ConnectionInterface ? $resolved : null;
        }

        return null;
    }
}
