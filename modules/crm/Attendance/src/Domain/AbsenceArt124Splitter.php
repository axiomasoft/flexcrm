<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

final class AbsenceArt124Splitter
{
    public function split(
        DateTimeImmutable $vacationStart, DateTimeImmutable $vacationEnd,
        DateTimeImmutable $sickStart, DateTimeImmutable $sickEnd, string $reason, array $holidays,
    ): ?array {
        if ($vacationStart >= $vacationEnd || $sickStart >= $sickEnd) {
            throw new InvalidArgumentException('Absence periods must be nonempty.');
        }
        if ($reason !== 'own_illness' || $vacationEnd <= $sickStart || $sickEnd <= $vacationStart) {
            return null;
        }
        $restore = 0;
        for ($day = max($vacationStart, $sickStart); $day < min($vacationEnd, $sickEnd); $day = $day->modify('+1 day')) {
            $restore += (int) !in_array($day->format('Y-m-d'), $holidays, true);
        }
        $segments = [];
        if ($vacationStart < $sickStart) {
            $segments[] = ['vacation', $vacationStart, $sickStart];
        }
        $segments[] = ['sick_leave', $sickStart, $sickEnd];
        if ($sickEnd < $vacationEnd) {
            $segments[] = ['vacation', $sickEnd, $vacationEnd];
        }

        return ['restore_days' => $restore, 'segments' => $segments];
    }
}
