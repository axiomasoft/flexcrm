<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use JsonSerializable;

/**
 * Immutable non-negative integer duration in whole seconds (strictly zero `float`).
 */
final readonly class DurationSeconds implements JsonSerializable
{
    private const int MAX_SECONDS = 2_147_483_647;

    private function __construct(
        public int $seconds,
    ) {
        if ($seconds < 0 || $seconds > self::MAX_SECONDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_duration',
                detail: sprintf('Duration seconds must be an integer within [0..%d].', self::MAX_SECONDS),
                context: ['seconds' => $seconds],
            );
        }
    }

    #[\NoDiscard]
    public static function zero(): self
    {
        return new self(0);
    }

    #[\NoDiscard]
    public static function fromInt(int $seconds): self
    {
        return new self($seconds);
    }

    /**
     * Strictly accepts only whole integers or canonical integer strings; rejects floats/decimals (e.g. 12.5).
     */
    #[\NoDiscard]
    public static function fromInput(mixed $raw): self
    {
        if (is_int($raw)) {
            return new self($raw);
        }

        if (is_string($raw) && preg_match('/\A[0-9]+\z/', trim($raw)) === 1) {
            $parsed = filter_var(trim($raw), FILTER_VALIDATE_INT);
            if (is_int($parsed)) {
                return new self($parsed);
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'tasks.invalid_duration',
            detail: 'duration_seconds must be a non-negative integer (fractional or float values are forbidden).',
        );
    }

    #[\NoDiscard]
    public function add(self $other): self
    {
        $sum = $this->seconds + $other->seconds;
        if ($sum > self::MAX_SECONDS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_duration',
                detail: 'Accumulated duration exceeds integer seconds bound.',
            );
        }

        return new self($sum);
    }

    #[\NoDiscard]
    public function equals(self $other): bool
    {
        return $this->seconds === $other->seconds;
    }

    #[\NoDiscard]
    public function isZero(): bool
    {
        return $this->seconds === 0;
    }

    public function jsonSerialize(): int
    {
        return $this->seconds;
    }
}
