<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonSerializable;

/**
 * Signed integer working-minute lag interpreted against `Calendar` production calendars.
 */
final readonly class LagWorkMinutes implements JsonSerializable
{
    public const int MIN_MINUTES = -525_600;

    public const int MAX_MINUTES = 525_600;

    private function __construct(
        public int $minutes,
    ) {
        if ($minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_lag_minutes',
                detail: sprintf('lag_work_minutes must be within [%d..%d].', self::MIN_MINUTES, self::MAX_MINUTES),
                context: ['lag_work_minutes' => $minutes],
            );
        }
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
    public function isZero(): bool
    {
        return $this->minutes === 0;
    }

    public function jsonSerialize(): int
    {
        return $this->minutes;
    }
}
