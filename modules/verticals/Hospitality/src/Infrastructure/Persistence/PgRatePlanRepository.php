<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\RatePlanRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Property;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RatePlan;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RoomType;
use FlexCrm\Verticals\Hospitality\Domain\Entities\SeasonalRate;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use Illuminate\Database\ConnectionInterface;
use stdClass;
use Throwable;

/**
 * PostgreSQL 19 repository for `htl_properties`, `htl_room_types`, `htl_rate_plans`, and `htl_seasonal_rates`.
 * Maps PG 19 `WITHOUT OVERLAPS` temporal primary key violations (`23P01`) to
 * `409 hospitality.seasonal_rate_period_overlap`.
 */
final readonly class PgRatePlanRepository implements RatePlanRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findProperty(string $companyId, string $propertyId): ?Property
    {
        $row = $this->conn()->selectOne(
            'SELECT id, account_id, company_id, code, name, timezone, checkin_time::text AS checkin_time, checkout_time::text AS checkout_time, currency
               FROM vert_hospitality.htl_properties
              WHERE company_id = ?::uuid AND id = ?::uuid
              LIMIT 1',
            [$companyId, $propertyId],
        );

        if ($row === null) {
            return null;
        }

        $d = $row instanceof stdClass ? (array) $row : (array) $row;

        return new Property(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            code: (string) ($d['code'] ?? ''),
            name: (string) ($d['name'] ?? ''),
            timezone: (string) ($d['timezone'] ?? 'Europe/Moscow'),
            checkinTime: (string) ($d['checkin_time'] ?? '14:00:00'),
            checkoutTime: (string) ($d['checkout_time'] ?? '12:00:00'),
            currency: (string) ($d['currency'] ?? 'RUB'),
        );
    }

    public function findRoomType(string $companyId, string $roomTypeId): ?RoomType
    {
        $row = $this->conn()->selectOne(
            'SELECT id, account_id, company_id, property_id, code, name, base_occupancy, max_occupancy
               FROM vert_hospitality.htl_room_types
              WHERE company_id = ?::uuid AND id = ?::uuid
              LIMIT 1',
            [$companyId, $roomTypeId],
        );

        return $row !== null ? self::hydrateRoomType($row) : null;
    }

    public function listRoomTypesByProperty(string $companyId, string $propertyId): array
    {
        $rows = $this->conn()->select(
            'SELECT id, account_id, company_id, property_id, code, name, base_occupancy, max_occupancy
               FROM vert_hospitality.htl_room_types
              WHERE company_id = ?::uuid AND property_id = ?::uuid
              ORDER BY code ASC, id ASC',
            [$companyId, $propertyId],
        );

        return array_map(self::hydrateRoomType(...), $rows);
    }

    public function findRatePlan(string $companyId, string $ratePlanId): ?RatePlan
    {
        $row = $this->conn()->selectOne(
            'SELECT id, account_id, company_id, property_id, code, name, meal_plan, cancellation_kind, vat_rate_code
               FROM vert_hospitality.htl_rate_plans
              WHERE company_id = ?::uuid AND id = ?::uuid
              LIMIT 1',
            [$companyId, $ratePlanId],
        );

        if ($row === null) {
            return null;
        }

        $d = $row instanceof stdClass ? (array) $row : (array) $row;

        return new RatePlan(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            propertyId: (string) ($d['property_id'] ?? ''),
            code: (string) ($d['code'] ?? ''),
            name: (string) ($d['name'] ?? ''),
            mealPlan: (string) ($d['meal_plan'] ?? 'ro'),
            cancellationKind: (string) ($d['cancellation_kind'] ?? 'flexible'),
            vatRateCode: (string) ($d['vat_rate_code'] ?? 'vat_0'),
        );
    }

    public function listSeasonalRatesOverlapping(
        string $companyId,
        string $roomTypeId,
        string $ratePlanId,
        StayPeriod $period,
    ): array {
        $rows = $this->conn()->select(
            'SELECT account_id, company_id, room_type_id, rate_plan_id, valid_period::text AS valid_period,
                    nightly_rate_minor, extra_guest_rate_minor, min_stay_nights, currency
               FROM vert_hospitality.htl_seasonal_rates
              WHERE company_id = ?::uuid
                AND room_type_id = ?::uuid
                AND rate_plan_id = ?::uuid
                AND valid_period && ?::daterange
              ORDER BY lower(valid_period) ASC',
            [$companyId, $roomTypeId, $ratePlanId, $period->toPgDateRange()],
        );

        $rates = [];
        foreach ($rows as $row) {
            $d = $row instanceof stdClass ? (array) $row : (array) $row;
            $rates[] = new SeasonalRate(
                accountId: (string) ($d['account_id'] ?? ''),
                companyId: (string) ($d['company_id'] ?? ''),
                roomTypeId: (string) ($d['room_type_id'] ?? ''),
                ratePlanId: (string) ($d['rate_plan_id'] ?? ''),
                validPeriod: StayPeriod::fromPgDateRange((string) ($d['valid_period'] ?? '')),
                nightlyRateMinor: (int) ($d['nightly_rate_minor'] ?? 0),
                extraGuestRateMinor: (int) ($d['extra_guest_rate_minor'] ?? 0),
                minStayNights: (int) ($d['min_stay_nights'] ?? 1),
                currency: (string) ($d['currency'] ?? 'RUB'),
            );
        }

        return $rates;
    }

    public function saveSeasonalRate(SeasonalRate $rate): SeasonalRate
    {
        try {
            $this->conn()->statement(
                'INSERT INTO vert_hospitality.htl_seasonal_rates (
                    account_id, company_id, room_type_id, rate_plan_id, valid_period,
                    nightly_rate_minor, extra_guest_rate_minor, min_stay_nights, currency
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::daterange,
                    ?, ?, ?, ?
                )',
                [
                    $rate->accountId,
                    $rate->companyId,
                    $rate->roomTypeId,
                    $rate->ratePlanId,
                    $rate->validPeriod->toPgDateRange(),
                    $rate->nightlyRateMinor,
                    $rate->extraGuestRateMinor,
                    $rate->minStayNights,
                    $rate->currency,
                ],
            );
        } catch (Throwable $error) {
            if (PgReservationRepository::isExclusionViolation($error)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'hospitality.seasonal_rate_period_overlap',
                    detail: sprintf(
                        'Seasonal rate valid_period %s overlaps an existing rate (PG 19 WITHOUT OVERLAPS).',
                        $rate->validPeriod->toPgDateRange(),
                    ),
                    httpStatusOverride: 409,
                    previous: $error,
                );
            }

            throw $error;
        }

        return $rate;
    }

    private static function hydrateRoomType(mixed $row): RoomType
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;

        return new RoomType(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            propertyId: (string) ($d['property_id'] ?? ''),
            code: (string) ($d['code'] ?? ''),
            name: (string) ($d['name'] ?? ''),
            baseOccupancy: (int) ($d['base_occupancy'] ?? 1),
            maxOccupancy: (int) ($d['max_occupancy'] ?? 1),
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
