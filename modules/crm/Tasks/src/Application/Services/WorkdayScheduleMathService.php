<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Services;

use Closure;
use DateTimeImmutable;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\LagWorkMinutes;

/**
 * Calculates dependency lags (`lag_work_minutes`) and template `relativeOffset` dates
 * over `Calendar` production calendars (`WorkCalendarReader`, handling weekends, holidays,
 * and shortened `-1h` pre-holiday days without `Attendance` dependency).
 */
final readonly class WorkdayScheduleMathService
{
    private const int WORKDAY_START_HOUR = 9;

    private const int MAX_SCAN_DAYS = 3660;

    private const int RANGE_DAYS = 90;

    private const int DEFAULT_BUDGET_NS = 5_000_000_000;

    /** @param (Closure(string, DateTimeImmutable, DateTimeImmutable): array<string, int>)|null $minutesInRange */
    public function __construct(
        private WorkCalendarReader $calendar,
        private ?Closure $minutesInRange = null,
    ) {}

    /**
     * Resolves the earliest constrained successor boundary (`start` for `FS`/`SS`, `finish` for `FF`/`SF`).
     *
     * @return array{constrainedBoundary: string, earliestAt: DateTimeImmutable}
     */
    #[\NoDiscard]
    public function calculateDependencyConstraint(
        DependencyType $dependencyType,
        DateTimeImmutable $predecessorStart,
        DateTimeImmutable $predecessorFinish,
        LagWorkMinutes $lag,
        string $companyId,
    ): array {
        $anchor = $dependencyType->anchorBoundary() === 'finish'
            ? $predecessorFinish
            : $predecessorStart;

        return [
            'constrainedBoundary' => $dependencyType->constrainedBoundary(),
            'earliestAt' => $this->addWorkMinutes($companyId, $anchor, $lag->minutes),
        ];
    }

    /**
     * Advances (or rewinds for negative lag) `$anchor` by `$lagWorkMinutes` working minutes
     * respecting variable daily working-minute capacities (e.g. 480 standard, 420 pre-holiday `-1h`, 0 weekend/holiday).
     */
    #[\NoDiscard]
    public function addWorkMinutes(string $companyId, DateTimeImmutable $anchor, int $lagWorkMinutes): DateTimeImmutable
    {
        if ($lagWorkMinutes === 0) {
            return $anchor;
        }

        return $lagWorkMinutes > 0
            ? $this->advanceForwardMinutes($companyId, $anchor, $lagWorkMinutes)
            : $this->rewindBackwardMinutes($companyId, $anchor, abs($lagWorkMinutes));
    }

    /**
     * Advances a date by `$workDaysOffset` working days using `WorkCalendarReader`.
     */
    #[\NoDiscard]
    public function addWorkDays(
        string $companyId,
        DateTimeImmutable $anchor,
        int $workDaysOffset,
        ?int $deadlineMonotonicNs = null,
    ): DateTimeImmutable {
        if ($workDaysOffset < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_relative_offset',
                detail: 'Template relativeOffset workdays must be >= 0.',
            );
        }

        $deadlineMonotonicNs ??= hrtime(true) + self::DEFAULT_BUDGET_NS;
        $remaining = max(1, $workDaysOffset);
        $cursor = $workDaysOffset === 0 ? $anchor : $anchor->modify('+1 day');
        $closedDays = 0;
        while ($closedDays < self::MAX_SCAN_DAYS) {
            self::checkDeadline($deadlineMonotonicNs);
            // Widen the search for the next working day across consecutive closures.
            $span = min(self::RANGE_DAYS, max($remaining, $closedDays + 1), self::MAX_SCAN_DAYS - $closedDays);
            $through = $cursor->modify('+'.($span - 1).' days');
            $minutes = $this->minutesInRange !== null ? ($this->minutesInRange)($companyId, $cursor, $through) : [];
            for ($day = 0; $day < $span; ++$day) {
                self::checkDeadline($deadlineMonotonicNs);
                $ymd = $cursor->format('Y-m-d');
                $working = isset($minutes[$ymd]) ? $minutes[$ymd] > 0 : $this->calendar->isWorkingDay($companyId, $cursor);
                if ($working) {
                    if (--$remaining === 0) {
                        self::checkDeadline($deadlineMonotonicNs);

                        return $cursor;
                    }
                    $closedDays = 0;
                } else {
                    ++$closedDays;
                }
                $cursor = $cursor->modify('+1 day');
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'tasks.calendar_horizon_exceeded',
            detail: 'No working date within the calendar scan horizon.',
        );
    }

    private static function checkDeadline(int $deadlineMonotonicNs): void
    {
        if (hrtime(true) >= $deadlineMonotonicNs) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'protocol.deadline_exceeded',
                detail: 'The scheduling deadline elapsed before the next calendar read.',
                context: ['remaining_ms' => 0],
            );
        }
    }

    private function advanceForwardMinutes(string $companyId, DateTimeImmutable $anchor, int $minutes): DateTimeImmutable
    {
        $cursor = $anchor;
        $remaining = $minutes;
        $guard = 0;

        while ($remaining > 0 && $guard < self::MAX_SCAN_DAYS) {
            ++$guard;
            $capacity = $this->calendar->workMinutesOnDate($companyId, $cursor);
            if ($capacity > 0) {
                $dayStart = $cursor->setTime(self::WORKDAY_START_HOUR, 0, 0);
                $dayEnd = $dayStart->modify('+'.$capacity.' minutes');
                if ($cursor < $dayStart) {
                    $cursor = $dayStart;
                }
                if ($cursor < $dayEnd) {
                    $available = intdiv($dayEnd->getTimestamp() - $cursor->getTimestamp(), 60);
                    if ($remaining <= $available) {
                        return $cursor->modify('+'.$remaining.' minutes');
                    }
                    $remaining -= $available;
                }
            }

            $cursor = $cursor->setTime(self::WORKDAY_START_HOUR, 0, 0)->modify('+1 day');
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'tasks.calendar_horizon_exceeded',
            detail: 'Exceeded maximum workday scan horizon while calculating dependency lag.',
        );
    }

    private function rewindBackwardMinutes(string $companyId, DateTimeImmutable $anchor, int $minutes): DateTimeImmutable
    {
        $cursor = $anchor;
        $remaining = $minutes;
        $guard = 0;

        while ($remaining > 0 && $guard < self::MAX_SCAN_DAYS) {
            ++$guard;
            $capacity = $this->calendar->workMinutesOnDate($companyId, $cursor);
            if ($capacity > 0) {
                $dayStart = $cursor->setTime(self::WORKDAY_START_HOUR, 0, 0);
                $dayEnd = $dayStart->modify('+'.$capacity.' minutes');
                if ($cursor > $dayEnd) {
                    $cursor = $dayEnd;
                }
                if ($cursor > $dayStart) {
                    $available = intdiv($cursor->getTimestamp() - $dayStart->getTimestamp(), 60);
                    if ($remaining <= $available) {
                        return $cursor->modify('-'.$remaining.' minutes');
                    }
                    $remaining -= $available;
                }
            }

            $prevDay = $cursor->setTime(self::WORKDAY_START_HOUR, 0, 0)->modify('-1 day');
            $prevCapacity = $this->calendar->workMinutesOnDate($companyId, $prevDay);
            $cursor = $prevCapacity > 0
                ? $prevDay->modify('+'.$prevCapacity.' minutes')
                : $prevDay->setTime(23, 59, 0);
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'tasks.calendar_horizon_exceeded',
            detail: 'Exceeded maximum workday scan horizon while calculating negative dependency lag.',
        );
    }
}
