<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RatePlan;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RoomType;
use FlexCrm\Verticals\Hospitality\Domain\Entities\SeasonalRate;
use FlexCrm\Verticals\Hospitality\Domain\Policies\StayQuoteCalculator;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use PHPUnit\Framework\TestCase;

final class StayQuoteCalculatorTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-9300-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-9300-7000-8000-000000000002';
    private const string PROPERTY_ID = '0194f3a0-9300-7000-8000-000000000003';
    private const string ROOM_TYPE_ID = '0194f3a0-9300-7000-8000-000000000004';
    private const string RATE_PLAN_ID = '0194f3a0-9300-7000-8000-000000000005';

    public function testCalculatesMultiSeasonStayWithoutFloatDrift(): void
    {
        $calculator = new StayQuoteCalculator();
        $roomType = new RoomType(
            id: self::ROOM_TYPE_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: self::PROPERTY_ID,
            code: 'DLX',
            name: 'Deluxe King',
            baseOccupancy: 2,
            maxOccupancy: 3,
        );
        $ratePlan = new RatePlan(
            id: self::RATE_PLAN_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: self::PROPERTY_ID,
            code: 'BAR_RO',
            name: 'Best Available Room Only',
            mealPlan: 'ro',
            cancellationKind: 'flexible',
            vatRateCode: 'vat_0',
        );

        // Two contiguous non-overlapping seasons: May [2026-05-01, 2026-06-01) and June [2026-06-01, 2026-07-01)
        $seasonalRates = [
            new SeasonalRate(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                roomTypeId: self::ROOM_TYPE_ID,
                ratePlanId: self::RATE_PLAN_ID,
                validPeriod: StayPeriod::fromDates('2026-05-01', '2026-06-01'),
                nightlyRateMinor: 1_000_000, // 10 000.00 RUB
                extraGuestRateMinor: 250_000, // 2 500.00 RUB
                minStayNights: 2,
                currency: 'RUB',
            ),
            new SeasonalRate(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                roomTypeId: self::ROOM_TYPE_ID,
                ratePlanId: self::RATE_PLAN_ID,
                validPeriod: StayPeriod::fromDates('2026-06-01', '2026-07-01'),
                nightlyRateMinor: 1_500_000, // 15 000.00 RUB
                extraGuestRateMinor: 300_000, // 3 000.00 RUB
                minStayNights: 2,
                currency: 'RUB',
            ),
        ];

        // 4 nights: May 30, May 31 (2 x 1_250_000) + June 1, June 2 (2 x 1_800_000) = 6_100_000 minor
        // Discount 101 minor distributed via Hamilton largest-remainder across 4 nights
        // Ancillary: 2 x breakfast @ 120_005 minor (net 240_010, VAT 22% = 52_802, gross = 292_812)
        $quote = $calculator->calculateStayQuote(
            stayPeriod: StayPeriod::fromDates('2026-05-30', '2026-06-03'),
            roomType: $roomType,
            ratePlan: $ratePlan,
            seasonalRates: $seasonalRates,
            adultsCount: 3,
            childrenCount: 0,
            ancillaryItems: [
                [
                    'service_code' => 'breakfast',
                    'description' => 'Buffet breakfast',
                    'quantity_fixed6' => '2.000000',
                    'unit_price_net_minor' => 120_005,
                ],
                [
                    'service_code' => 'minibar',
                    'description' => 'Sparkling water & snacks',
                    'quantity_fixed6' => '1.500000',
                    'unit_price_net_minor' => 33_333,
                ],
            ],
            accommodationDiscountMinor: 101,
        );

        self::assertSame(4, $quote['nights']);
        self::assertSame('RUB', $quote['currency']);
        self::assertSame(6_100_000 - 101, $quote['accommodation_net_minor']);
        self::assertSame(0, $quote['accommodation_vat_minor']);
        self::assertSame($quote['accommodation_net_minor'], $quote['accommodation_gross_minor']);

        // Breakfast: 240_010 * 22% = 52_802.20 -> 52_802; Minibar: 33_333 * 1.5 = 49_999.5 -> 50_000 * 22% = 11_000
        self::assertSame(240_010 + 50_000, $quote['ancillary_net_minor']);
        self::assertSame(52_802 + 11_000, $quote['ancillary_vat_minor']);
        self::assertSame($quote['ancillary_net_minor'] + $quote['ancillary_vat_minor'], $quote['ancillary_gross_minor']);

        self::assertSame(
            $quote['total_net_minor'] + $quote['total_vat_minor'],
            $quote['total_gross_minor'],
        );

        $sumNightly = 0;
        foreach ($quote['nightly_breakdown'] as $night) {
            self::assertSame('vat_0', $night['vat_rate_code']);
            self::assertSame(0, $night['vat_minor']);
            $sumNightly += $night['net_minor'];
        }
        self::assertSame($quote['accommodation_net_minor'], $sumNightly);
    }

    public function testRejectsInvertedOrEmptyStayPeriod(): void
    {
        $this->expectException(DomainProblem::class);
        $_ = StayPeriod::fromDates('2026-06-05', '2026-06-05');
    }

    public function testRejectsOccupancyExceedingMax(): void
    {
        $calculator = new StayQuoteCalculator();
        $roomType = new RoomType(
            id: self::ROOM_TYPE_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: self::PROPERTY_ID,
            code: 'STD',
            name: 'Standard',
            baseOccupancy: 1,
            maxOccupancy: 2,
        );
        $ratePlan = new RatePlan(
            id: self::RATE_PLAN_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: self::PROPERTY_ID,
            code: 'RO',
            name: 'Room Only',
        );

        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('exceed max occupancy');
        $_ = $calculator->calculateStayQuote(
            stayPeriod: StayPeriod::fromDates('2026-06-01', '2026-06-03'),
            roomType: $roomType,
            ratePlan: $ratePlan,
            seasonalRates: [],
            adultsCount: 2,
            childrenCount: 1,
        );
    }
}
