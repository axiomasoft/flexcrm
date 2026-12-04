<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class SeasonalRate
{
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $roomTypeId,
        public string $ratePlanId,
        public StayPeriod $validPeriod,
        public int $nightlyRateMinor,
        public int $extraGuestRateMinor = 0,
        public int $minStayNights = 1,
        public string $currency = 'RUB',
    ) {}
}
