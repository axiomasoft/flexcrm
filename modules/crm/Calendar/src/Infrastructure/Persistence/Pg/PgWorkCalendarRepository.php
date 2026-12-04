<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\Contracts\WorkCalendarRepository;
use FlexCrm\Modules\Calendar\Domain\Entities\WorkCalendar;
use FlexCrm\Modules\Calendar\Domain\Entities\WorkCalendarException;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Sole canonical owner of Russian Federation production calendar (`RU_FEDERAL`, `calendar.work_calendars`
 * and `calendar.work_calendar_exceptions`, `ADR-N15`, `CF-18`).
 *
 * 2026 reference baseline (40-hour, 5-day week): 247 working days, 118 weekend/holiday days,
 * 4 shortened pre-holiday (-1h) days = 1 972 hours (118 320 minutes).
 */
final readonly class PgWorkCalendarRepository implements WorkCalendarRepository
{
    /** @var list<string> */
    private const array FEDERAL_HOLIDAYS_MD = [
        '01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08',
        '02-23', '03-08', '05-01', '05-09', '06-12', '11-04',
    ];

    /** @var array<int, array{off: list<string>, on: list<string>}> */
    private const array FEDERAL_TRANSFERS = [
        2026 => [
            'off' => ['01-09', '03-09', '05-11', '12-31'],
            'on' => [],
        ],
        2027 => [
            'off' => ['02-22', '05-03', '05-10', '06-14', '11-05', '12-31'],
            'on' => ['02-20'],
        ],
    ];

    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $db
     */
    public function __construct(
        private mixed $db = null,
    ) {}

    public function findByCode(string $companyId, string $calendarCode = 'RU_FEDERAL'): ?WorkCalendar
    {
        $conn = $this->resolveConnection();
        if ($conn !== null) {
            $row = $conn->selectOne(
                'SELECT * FROM calendar.work_calendars WHERE company_id = ?::uuid AND calendar_code = ? LIMIT 1',
                [$companyId, $calendarCode],
            );
            if ($row !== null) {
                $d = $row instanceof stdClass ? (array) $row : (array) $row;

                return new WorkCalendar(
                    id: (string) ($d['id'] ?? ''),
                    companyId: (string) ($d['company_id'] ?? $companyId),
                    calendarCode: (string) ($d['calendar_code'] ?? $calendarCode),
                    title: (string) ($d['title'] ?? 'Производственный календарь РФ'),
                    standardWeekMinutes: (int) ($d['standard_week_minutes'] ?? 2400),
                    timezone: (string) ($d['timezone'] ?? 'Europe/Moscow'),
                );
            }
        }

        if ($calendarCode === 'RU_FEDERAL') {
            return new WorkCalendar(
                id: '0194f3a0-0000-7000-8000-000000002026',
                companyId: $companyId,
                calendarCode: 'RU_FEDERAL',
                title: 'Производственный календарь РФ',
                standardWeekMinutes: 2400,
                timezone: 'Europe/Moscow',
            );
        }

        return null;
    }

    public function listExceptionsInRange(
        string $companyId,
        string $calendarCode,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array {
        $conn = $this->resolveConnection();
        if ($conn === null) {
            return self::buildRuFederalExceptionsForRange($companyId, '0194f3a0-0000-7000-8000-000000002026', $fromDate, $toDate);
        }

        $rows = $conn->select(
            'SELECT e.calendar_id, e.company_id, e.exception_on, e.day_kind, e.work_minutes
             FROM calendar.work_calendar_exceptions e
             JOIN calendar.work_calendars c ON c.id = e.calendar_id AND c.company_id = e.company_id
             WHERE e.company_id = ?::uuid
               AND c.calendar_code = ?
               AND e.exception_on >= ?::date
               AND e.exception_on <= ?::date
             ORDER BY e.exception_on ASC',
            [$companyId, $calendarCode, $fromDate->format('Y-m-d'), $toDate->format('Y-m-d')],
        );

        $out = [];
        foreach ($rows as $row) {
            $d = $row instanceof stdClass ? (array) $row : (array) $row;
            $out[] = new WorkCalendarException(
                calendarId: (string) ($d['calendar_id'] ?? ''),
                companyId: (string) ($d['company_id'] ?? $companyId),
                exceptionOn: new DateTimeImmutable((string) ($d['exception_on'] ?? '2026-01-01'), new DateTimeZone('UTC')),
                dayKind: (string) ($d['day_kind'] ?? 'holiday'),
                workMinutes: (int) ($d['work_minutes'] ?? 0),
            );
        }

        return $out;
    }

    public function upsertExceptions(string $companyId, string $calendarCode, array $exceptions): int
    {
        $conn = $this->resolveConnection();
        if ($conn === null || $exceptions === []) {
            return count($exceptions);
        }

        $calendar = $this->findByCode($companyId, $calendarCode);
        if ($calendar === null) {
            return 0;
        }

        $count = 0;
        foreach ($exceptions as $exc) {
            $conn->statement(
                'INSERT INTO calendar.work_calendar_exceptions (calendar_id, company_id, exception_on, day_kind, work_minutes)
                 VALUES (?::uuid, ?::uuid, ?::date, ?, ?)
                 ON CONFLICT (calendar_id, exception_on) DO UPDATE
                     SET day_kind = EXCLUDED.day_kind,
                         work_minutes = EXCLUDED.work_minutes',
                [
                    $calendar->id,
                    $companyId,
                    $exc->exceptionOn->format('Y-m-d'),
                    $exc->dayKind,
                    $exc->workMinutes,
                ],
            );
            ++$count;
        }

        return $count;
    }

    /**
     * Generates deterministic `RU_FEDERAL` exceptions (holidays, weekend transfers, shortened pre-holidays)
     * for any date range using the official RF Government schedule.
     *
     * @return list<WorkCalendarException>
     */
    #[\NoDiscard]
    public static function buildRuFederalExceptionsForRange(
        string $companyId,
        string $calendarId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array {
        $utc = new DateTimeZone('UTC');
        $cursor = new DateTimeImmutable($fromDate->format('Y-m-d'), $utc);
        $end = new DateTimeImmutable($toDate->format('Y-m-d'), $utc);

        $exceptions = [];
        while ($cursor <= $end) {
            $classification = self::classifyFederalDate($cursor);
            if ($classification->kind !== ProductionDayClassification::WORKDAY && $classification->kind !== ProductionDayClassification::WEEKEND) {
                $dbKind = match ($classification->kind) {
                    ProductionDayClassification::PRE_HOLIDAY_SHORT => 'shortened_preholiday',
                    ProductionDayClassification::WEEKEND_TRANSFER_WORKDAY => 'weekend_transfer_workday',
                    ProductionDayClassification::REGIONAL_HOLIDAY => 'regional_holiday',
                    default => 'holiday',
                };
                $exceptions[] = new WorkCalendarException(
                    calendarId: $calendarId,
                    companyId: $companyId,
                    exceptionOn: $cursor,
                    dayKind: $dbKind,
                    workMinutes: $classification->workMinutes,
                );
            }
            $cursor = $cursor->modify('+1 day');
        }

        return $exceptions;
    }

    #[\NoDiscard]
    public static function classifyFederalDate(DateTimeImmutable $date): ProductionDayClassification
    {
        $year = (int) $date->format('Y');
        $md = $date->format('m-d');
        $weekday = (int) $date->format('N');
        $tomorrow = $date->modify('+1 day');
        $tomorrowMd = $tomorrow->format('m-d');

        $transfers = self::FEDERAL_TRANSFERS[$year] ?? ['off' => [], 'on' => []];
        $isFederalHoliday = in_array($md, self::FEDERAL_HOLIDAYS_MD, true);
        $isTransferredOff = in_array($md, $transfers['off'], true);
        $isTransferredOn = in_array($md, $transfers['on'], true);
        $isWeekend = $weekday > 5 && ! $isTransferredOn;

        $isPreHoliday = ! $isFederalHoliday
            && ! $isTransferredOff
            && ! $isWeekend
            && (in_array($tomorrowMd, self::FEDERAL_HOLIDAYS_MD, true) || $isTransferredOn);

        if ($isFederalHoliday) {
            return new ProductionDayClassification(
                dateYmd: $date->format('Y-m-d'),
                kind: ProductionDayClassification::HOLIDAY,
                workMinutes: 0,
                preHoliday: false,
            );
        }

        if ($isTransferredOff || $isWeekend) {
            return new ProductionDayClassification(
                dateYmd: $date->format('Y-m-d'),
                kind: ProductionDayClassification::WEEKEND,
                workMinutes: 0,
                preHoliday: false,
            );
        }

        if ($isPreHoliday) {
            return new ProductionDayClassification(
                dateYmd: $date->format('Y-m-d'),
                kind: ProductionDayClassification::PRE_HOLIDAY_SHORT,
                workMinutes: 420,
                preHoliday: true,
            );
        }

        if ($isTransferredOn) {
            return new ProductionDayClassification(
                dateYmd: $date->format('Y-m-d'),
                kind: ProductionDayClassification::WEEKEND_TRANSFER_WORKDAY,
                workMinutes: 480,
                preHoliday: false,
            );
        }

        return new ProductionDayClassification(
            dateYmd: $date->format('Y-m-d'),
            kind: ProductionDayClassification::WORKDAY,
            workMinutes: 480,
            preHoliday: false,
        );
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
