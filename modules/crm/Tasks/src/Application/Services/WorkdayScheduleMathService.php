<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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

    public function __construct(
        private WorkCalendarReader $calendar,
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
    public function addWorkDays(string $companyId, DateTimeImmutable $anchor, int $workDaysOffset): DateTimeImmutable
    {
        if ($workDaysOffset < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_relative_offset',
                detail: 'Template relativeOffset workdays must be >= 0.',
            );
        }

        $cursor = $anchor;
        $steps = 0;

        if ($workDaysOffset === 0) {
            while (! $this->calendar->isWorkingDay($companyId, $cursor) && $steps < self::MAX_SCAN_DAYS) {
                $cursor = $cursor->modify('+1 day');
                ++$steps;
            }

            return $cursor;
        }

        $remaining = $workDaysOffset;
        while ($remaining > 0 && $steps < self::MAX_SCAN_DAYS) {
            $cursor = $cursor->modify('+1 day');
            ++$steps;
            if ($this->calendar->isWorkingDay($companyId, $cursor)) {
                --$remaining;
            }
        }

        return $cursor;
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
