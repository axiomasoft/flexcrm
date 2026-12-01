<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use InvalidArgumentException;

final class TkRfNormCalculator
{
    public function scheduledDay(int $fullTimeMinutes, int $fteBps = 10000, bool $preHoliday = false): int
    {
        if ($fullTimeMinutes < 0 || $fteBps < 1 || $fteBps > 10000) {
            throw new InvalidArgumentException('Invalid work schedule norm.');
        }

        return max(0, intdiv($fullTimeMinutes * $fteBps, 10000) - ($preHoliday ? 60 : 0));
    }

    public function summedOvertime(int $worked, int $calendarNorm, int $absenceNorm, bool $reduceForAbsences): int
    {
        $norm = max(0, $calendarNorm - ($reduceForAbsences ? $absenceNorm : 0));

        return max(0, $worked - $norm);
    }
}
