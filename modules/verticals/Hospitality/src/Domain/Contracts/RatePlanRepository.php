<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Contracts;

use FlexCrm\Verticals\Hospitality\Domain\Entities\Property;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RatePlan;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RoomType;
use FlexCrm\Verticals\Hospitality\Domain\Entities\SeasonalRate;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

interface RatePlanRepository
{
    public function findProperty(string $companyId, string $propertyId): ?Property;

    public function findRoomType(string $companyId, string $roomTypeId): ?RoomType;

    /**
     * @return list<RoomType>
     */
    public function listRoomTypesByProperty(string $companyId, string $propertyId): array;

    public function findRatePlan(string $companyId, string $ratePlanId): ?RatePlan;

    /**
     * @return list<SeasonalRate>
     */
    public function listSeasonalRatesOverlapping(
        string $companyId,
        string $roomTypeId,
        string $ratePlanId,
        StayPeriod $period,
    ): array;

    public function saveSeasonalRate(SeasonalRate $rate): SeasonalRate;
}
