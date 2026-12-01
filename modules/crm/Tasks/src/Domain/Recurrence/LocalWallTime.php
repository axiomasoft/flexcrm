<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Recurrence;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final class LocalWallTime
{
    /** Resolve the virtual local timestamp against UTC transition intervals in chronological order. */
    public function resolve(DateTimeImmutable $date, string $time, DateTimeZone $zone): DateTimeImmutable
    {
        $seconds = explode(':', $time);
        $wall = $date->getTimestamp() + (int) $seconds[0] * 3600 + (int) $seconds[1] * 60 + (int) $seconds[2];
        $transitions = $zone->getTransitions($wall - 172800, $wall + 172800);
        if ($transitions === false) {
            return (new DateTimeImmutable($date->format('Y-m-d').' '.$time, $zone));
        }

        $firstValidWall = null;
        foreach ($transitions as $index => $transition) {
            $utcStart = $transition['ts'];
            $utcEnd = $transitions[$index + 1]['ts'] ?? $wall + 172800;
            $offset = $transition['offset'];
            $instant = $wall - $offset;
            if ($utcStart <= $instant && $instant < $utcEnd) {
                return self::at($instant, $zone);
            }
            $localStart = $utcStart + $offset;
            $localMinute = intdiv($localStart, 60) * 60 + ($localStart % 60 > 0 ? 60 : 0);
            if ($localMinute > $wall && $localMinute < $utcEnd + $offset
                && ($firstValidWall === null || $localMinute < $firstValidWall[0])) {
                $firstValidWall = [$localMinute, $localMinute - $offset];
            }
        }

        if ($firstValidWall === null) {
            throw new LogicException('Could not resolve a local wall time.');
        }

        return self::at($firstValidWall[1], $zone);
    }

    private static function at(int $instant, DateTimeZone $zone): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$instant))->setTimezone($zone);
    }
}
