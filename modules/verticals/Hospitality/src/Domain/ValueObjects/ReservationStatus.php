<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\ValueObjects;

/**
 * Reservation lifecycle status matching `vert_hospitality.htl_reservations.status`.
 */
enum ReservationStatus: string
{
    case Hold = 'hold';
    case Confirmed = 'confirmed';
    case CheckedIn = 'checked_in';
    case CheckedOut = 'checked_out';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';
    case Voided = 'voided';

    #[\NoDiscard]
    public function occupiesRoom(): bool
    {
        return ! in_array($this, [self::Cancelled, self::NoShow, self::Voided], true);
    }

    #[\NoDiscard]
    public function canAssignRoom(): bool
    {
        return in_array($this, [self::Hold, self::Confirmed, self::CheckedIn], true);
    }

    #[\NoDiscard]
    public function canCheckIn(): bool
    {
        return in_array($this, [self::Hold, self::Confirmed], true);
    }

    #[\NoDiscard]
    public function canCheckOut(): bool
    {
        return $this === self::CheckedIn;
    }
}
