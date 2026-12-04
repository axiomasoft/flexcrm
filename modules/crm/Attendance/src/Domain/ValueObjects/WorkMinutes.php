<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Exact non-negative working time duration stored strictly in integer minutes (`0` float).
 */
final readonly class WorkMinutes
{
    public int $minutes;

    public function __construct(int $minutes)
    {
        if ($minutes < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.negative_work_minutes',
                detail: 'WorkMinutes must be >= 0.',
            );
        }

        $this->minutes = $minutes;
    }

    #[\NoDiscard]
    public static function zero(): self
    {
        return new self(0);
    }

    #[\NoDiscard]
    public static function fromInt(int $minutes): self
    {
        return new self($minutes);
    }

    #[\NoDiscard]
    public static function fromHoursAndMinutes(int $hours, int $minutes = 0): self
    {
        return new self(($hours * 60) + $minutes);
    }

    #[\NoDiscard]
    public function add(self $other): self
    {
        return new self($this->minutes + $other->minutes);
    }

    #[\NoDiscard]
    public function subtractClamped(int $deltaMinutes): self
    {
        return new self(max(0, $this->minutes - max(0, $deltaMinutes)));
    }

    /**
     * Part 1, Art. 95 TK RF: reduce pre-holiday workday duration by 60 minutes (1 hour).
     */
    #[\NoDiscard]
    public function applyPreHolidayReduction(bool $isPreHoliday): self
    {
        return $isPreHoliday ? $this->subtractClamped(60) : $this;
    }

    #[\NoDiscard]
    public function wholeHours(): int
    {
        return intdiv($this->minutes, 60);
    }

    #[\NoDiscard]
    public function remainingMinutes(): int
    {
        return $this->minutes % 60;
    }

    #[\NoDiscard]
    public function formatHoursMinutes(): string
    {
        return sprintf('%d:%02d', $this->wholeHours(), $this->remainingMinutes());
    }
}
