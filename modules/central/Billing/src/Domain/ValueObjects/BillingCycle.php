<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

/**
 * Canonical billing cycles for Modular Tariffs v2 (`ADR-N22`, `S05` §5.1 Formula 2).
 * Zero floats: cycle lengths are integer months and discounts are integer basis points.
 */
enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';

    public function monthsMultiplier(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Quarterly => 3,
            self::Annual => 12,
        };
    }

    /**
     * Canonical cycle discount in basis points (`0` / `500` = 5% / `1500` = 15%).
     */
    public function defaultDiscountBps(): int
    {
        return match ($this) {
            self::Monthly => 0,
            self::Quarterly => 500,
            self::Annual => 1500,
        };
    }
}
