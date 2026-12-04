<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\ValueObjects;

/**
 * Room housekeeping status matching `vert_hospitality.htl_rooms.housekeeping_status`.
 */
enum HousekeepingStatus: string
{
    case Clean = 'clean';
    case Dirty = 'dirty';
    case Inspected = 'inspected';
    case OutOfOrder = 'out_of_order';

    #[\NoDiscard]
    public function isReadyForCheckIn(): bool
    {
        return in_array($this, [self::Clean, self::Inspected], true);
    }
}
