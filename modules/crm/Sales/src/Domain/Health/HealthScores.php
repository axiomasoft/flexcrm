<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Health;

use InvalidArgumentException;

final readonly class HealthScores
{
    public function __construct(public int $engagement, public int $velocity, public int $friction, public int $payment)
    {
        foreach ([$engagement, $velocity, $friction, $payment] as $score) {
            if ($score < 0 || $score > 100) {
                throw new InvalidArgumentException('Health scores must be between 0 and 100.');
            }
        }
    }

    public function score(): int
    {
        return intdiv($this->engagement + $this->velocity + $this->friction + $this->payment + 2, 4);
    }
}
