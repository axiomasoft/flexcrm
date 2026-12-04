<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Calendar;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Production calendar reader consuming `Calendar` module's `ResolveProductionCalendarRangeQuery`
 * (or container-bound exception resolver) without direct cross-schema SQL or `Attendance` coupling
 * (`ADR-N15`, `CF-18`, Depth 3 -> Depth 4).
 */
final readonly class CalendarModuleWorkReader implements WorkCalendarReader
{
    public const int DEFAULT_WORKDAY_MINUTES = 480;

    public const int PREHOLIDAY_WORKDAY_MINUTES = 420;

    public const string CALENDAR_EXCEPTIONS_BINDING = 'flexcrm.calendar.work_calendar_exceptions';

    public const string CALENDAR_RANGE_QUERY_CLASS = 'FlexCrm\\Modules\\Calendar\\Application\\Queries\\ResolveProductionCalendarRangeQuery';

    public const string CALENDAR_RANGE_INPUT_CLASS = 'FlexCrm\\Modules\\Calendar\\Application\\Queries\\ResolveProductionCalendarRangeInput';

    /**
     * @param (Closure(string, string): ?int)|null $exceptionMinutesResolver `fn(string $companyId, string $ymd): ?int`
     * @param (Closure(string, DateTimeImmutable, DateTimeImmutable): array<string, int>)|object|null $calendarRangeQuery
     *     Optional `Calendar` `ResolveProductionCalendarRangeQuery` instance or callable returning `[ymd => workMinutes]`
     * @param (Closure(): ?OperationContext)|null $contextResolver
     */
    public function __construct(
        private ?Closure $exceptionMinutesResolver = null,
        private mixed $calendarRangeQuery = null,
        private ?Closure $contextResolver = null,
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

        return $isoDayOfWeek <= 5
            ? self::DEFAULT_WORKDAY_MINUTES
            : 0;
    }

    public function isWorkingDay(string $companyId, DateTimeImmutable $date): bool
    {
        return $this->workMinutesOnDate($companyId, $date) > 0;
    }

    /** @return array<string, int> Working minutes by local date, for dates supplied by the Calendar range query. */
    public function workMinutesInRange(string $companyId, DateTimeImmutable $from, DateTimeImmutable $through): array
    {
        if ($this->calendarRangeQuery instanceof Closure) {
            $output = ($this->calendarRangeQuery)($companyId, $from, $through);

            return self::minutesByDate($output);
        }

        return $this->invokeExecuteRangeQuery($companyId, $from->format('Y-m-d'), $through->format('Y-m-d'));
    }

    private function resolveFromCalendarQuery(string $companyId, DateTimeImmutable $date, string $ymd): ?int
    {
        $minutes = $this->workMinutesInRange($companyId, $date, $date);
        if (isset($minutes[$ymd])) {
            return $minutes[$ymd];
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

    /** @return array<string, int> */
    private function invokeExecuteRangeQuery(string $companyId, string $from, string $through): array
    {
        if (! is_object($this->calendarRangeQuery) || ! method_exists($this->calendarRangeQuery, 'execute')) {
            return [];
        }

        $ctx = $this->resolveOperationContext($companyId);
        if ($ctx === null) {
            return [];
        }

        $input = $this->buildRangeQueryInput($from, $through);
        if ($input === null) {
            return [];
        }

        $output = $this->calendarRangeQuery->execute($input, $ctx);
        if (! is_object($output)) {
            return self::minutesByDate($output);
        }

        $minutes = [];
        if (isset($output->days) && is_iterable($output->days)) {
            foreach ($output->days as $day) {
                if (is_object($day) && is_string($day->dateYmd ?? null) && is_int($day->workMinutes ?? null)) {
                    $minutes[$day->dateYmd] = $day->workMinutes;
                }
            }
        }
        if ($from === $through && ! isset($minutes[$from]) && is_int($output->totalWorkMinutes ?? null)) {
            $minutes[$from] = $output->totalWorkMinutes;
        }

        return $minutes;
    }

    /** @return array<string, int> */
    private static function minutesByDate(mixed $range): array
    {
        $minutes = [];
        if (is_array($range)) {
            foreach ($range as $day => $value) {
                if (is_string($day) && is_numeric($value)) {
                    $minutes[$day] = (int) $value;
                }
            }
        }

        return $minutes;
    }

    private function buildRangeQueryInput(string $from, string $through): mixed
    {
        if (class_exists(self::CALENDAR_RANGE_INPUT_CLASS)) {
            $inputClass = self::CALENDAR_RANGE_INPUT_CLASS;

            return new $inputClass($from, $through);
        }

        if (! is_object($this->calendarRangeQuery)) {
            return null;
        }

        $params = (new ReflectionMethod($this->calendarRangeQuery, 'execute'))->getParameters();
        $firstType = $params !== [] ? $params[0]->getType() : null;
        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'array') {
            return ['fromDate' => $from, 'toDate' => $through, 'calendarCode' => 'RU_FEDERAL'];
        }

        if (! $firstType instanceof ReflectionNamedType || in_array($firstType->getName(), ['object', 'stdClass', 'mixed'], true)) {
            return (object) ['fromDate' => $from, 'toDate' => $through, 'calendarCode' => 'RU_FEDERAL'];
        }

        return null;
    }

    private function resolveOperationContext(string $companyId): ?OperationContext
    {
        $bound = $this->contextResolver !== null ? ($this->contextResolver)() : null;
        $normalizedCompanyId = strtolower(trim($companyId));

        if ($bound instanceof OperationContext && $bound->activeCompanyId?->value === $normalizedCompanyId) {
            return $bound;
        }

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $normalizedCompanyId) !== 1) {
            return null;
        }

        $fallbackUuid = static fn (): UuidV7 => UuidV7::fromString(KernelUuidV7::generate());

        return new OperationContext(
            accountId: $bound instanceof OperationContext ? $bound->accountId : $fallbackUuid(),
            activeCompanyId: UuidV7::fromString($normalizedCompanyId),
            companyMode: 'company',
            visibleCompanyIds: [$normalizedCompanyId],
            actorUserId: $bound instanceof OperationContext ? $bound->actorUserId : $fallbackUuid(),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: $bound instanceof OperationContext ? $bound->licensedAppSlots : ['plan:base'],
            policyEpoch: $bound instanceof OperationContext ? $bound->policyEpoch : 0,
            operationId: $fallbackUuid(),
            idempotencyKey: null,
            traceparent: '00-11111111111111111111111111111111-1111111111111111-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}
