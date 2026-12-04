<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Policies;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RatePlan;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RoomType;
use FlexCrm\Verticals\Hospitality\Domain\Entities\SeasonalRate;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

/**
 * Exact nightly PMS stay quote & folio charge calculator using `Brick\Math` (zero float):
 * - Semi-open stay interval `[check_in, check_out)` across `htl_seasonal_rates`
 * - VAT 0% (Art. 164 NK RF) for `accommodation` and VAT 22% for ancillary services (`breakfast`, `minibar`, `spa`)
 * - Hamilton largest-remainder integer minor-unit allocation.
 */
final readonly class StayQuoteCalculator
{
    public const string QUANTITY_FIXED6_PATTERN = '/\A[0-9]{1,12}\.[0-9]{6}\z/';

    /** @var list<string> */
    private const array ANCILLARY_22_SERVICES = ['breakfast', 'minibar', 'spa'];

    /**
     * @param list<SeasonalRate> $seasonalRates
     * @param list<array{
     *   service_code: string,
     *   description: string,
     *   quantity_fixed6: string,
     *   unit_price_net_minor: int,
     *   vat_rate_code?: string|null,
     *   charge_date?: string|null
     * }> $ancillaryItems
     *
     * @return array{
     *   nights: int,
     *   currency: string,
     *   accommodation_net_minor: int,
     *   accommodation_vat_minor: int,
     *   accommodation_gross_minor: int,
     *   ancillary_net_minor: int,
     *   ancillary_vat_minor: int,
     *   ancillary_gross_minor: int,
     *   total_net_minor: int,
     *   total_vat_minor: int,
     *   total_gross_minor: int,
     *   nightly_breakdown: list<array{
     *     night_date: string,
     *     service_code: string,
     *     description: string,
     *     quantity_fixed6: string,
     *     unit_price_net_minor: int,
     *     net_minor: int,
     *     vat_rate_code: string,
     *     vat_minor: int,
     *     gross_minor: int
     *   }>,
     *   ancillary_breakdown: list<array{
     *     charge_date: string,
     *     service_code: string,
     *     description: string,
     *     quantity_fixed6: string,
     *     unit_price_net_minor: int,
     *     net_minor: int,
     *     vat_rate_code: string,
     *     vat_minor: int,
     *     gross_minor: int
     *   }>
     * }
     */
    #[\NoDiscard]
    public function calculateStayQuote(
        StayPeriod $stayPeriod,
        RoomType $roomType,
        RatePlan $ratePlan,
        array $seasonalRates,
        int $adultsCount,
        int $childrenCount = 0,
        array $ancillaryItems = [],
        int $accommodationDiscountMinor = 0,
    ): array {
        if ($adultsCount < 1 || $childrenCount < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_guest_count',
                detail: 'Adults count must be >= 1 and children count >= 0.',
            );
        }

        $totalGuests = $adultsCount + $childrenCount;
        if ($totalGuests > $roomType->maxOccupancy) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.occupancy_exceeded',
                detail: sprintf(
                    'Total guests (%d) exceed max occupancy (%d) for room type "%s".',
                    $totalGuests,
                    $roomType->maxOccupancy,
                    $roomType->code,
                ),
            );
        }

        if ($accommodationDiscountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_discount',
                detail: 'Accommodation discount must be non-negative.',
            );
        }

        $nights = $stayPeriod->nights();
        $extraAdults = max(0, $adultsCount - $roomType->baseOccupancy);
        $currency = 'RUB';
        $rawNightly = [];

        foreach ($stayPeriod->eachNight() as $nightDate) {
            $matchedRate = $this->findRateForNight($seasonalRates, $roomType->id, $ratePlan->id, $nightDate);
            if ($matchedRate === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.seasonal_rate_missing',
                    detail: sprintf(
                        'No seasonal rate configured for room type "%s", rate plan "%s" on "%s".',
                        $roomType->code,
                        $ratePlan->code,
                        $nightDate,
                    ),
                );
            }

            if ($nights < $matchedRate->minStayNights) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.min_stay_not_met',
                    detail: sprintf(
                        'Stay of %d night(s) does not meet minimum stay of %d night(s) for "%s".',
                        $nights,
                        $matchedRate->minStayNights,
                        $nightDate,
                    ),
                );
            }

            $currency = $matchedRate->currency;

            try {
                $extraFee = BigInteger::of($extraAdults)
                    ->multipliedBy($matchedRate->extraGuestRateMinor);
                $nightNet = BigInteger::of($matchedRate->nightlyRateMinor)
                    ->plus($extraFee)
                    ->toInt();
            } catch (MathException $e) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.quote_math_overflow',
                    detail: 'Nightly accommodation rate overflowed 64-bit integer minor units.',
                    previous: $e,
                );
            }

            $rawNightly[] = [
                'night_date' => $nightDate,
                'base_net_minor' => $nightNet,
            ];
        }

        $weights = array_map(
            static fn (array $row): int => $row['base_net_minor'],
            $rawNightly,
        );
        $allocatedDiscounts = $this->allocateHamilton($accommodationDiscountMinor, $weights);

        $accommodationVatCode = $this->resolveVatRateCode('accommodation', $ratePlan->vatRateCode);
        $nightlyBreakdown = [];
        $accommNet = 0;
        $accommVat = 0;
        $accommGross = 0;

        foreach ($rawNightly as $idx => $nightRow) {
            $netMinor = $nightRow['base_net_minor'] - $allocatedDiscounts[$idx];
            if ($netMinor < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.invalid_discount',
                    detail: 'Allocated accommodation discount exceeds nightly charge.',
                );
            }

            $vatMinor = $this->computeVatMinor($netMinor, $accommodationVatCode);
            $grossMinor = $netMinor + $vatMinor;

            $nightlyBreakdown[] = [
                'night_date' => $nightRow['night_date'],
                'service_code' => 'accommodation',
                'description' => sprintf('Room stay %s (%s)', $roomType->name, $nightRow['night_date']),
                'quantity_fixed6' => '1.000000',
                'unit_price_net_minor' => $netMinor,
                'net_minor' => $netMinor,
                'vat_rate_code' => $accommodationVatCode->value,
                'vat_minor' => $vatMinor,
                'gross_minor' => $grossMinor,
            ];

            $accommNet += $netMinor;
            $accommVat += $vatMinor;
            $accommGross += $grossMinor;
        }

        $ancillaryBreakdown = [];
        $ancNet = 0;
        $ancVat = 0;
        $ancGross = 0;

        foreach ($ancillaryItems as $item) {
            $calc = $this->calculateChargeTotals(
                serviceCode: $item['service_code'],
                quantityFixed6: $item['quantity_fixed6'],
                unitPriceNetMinor: $item['unit_price_net_minor'],
                explicitVatRateCode: $item['vat_rate_code'] ?? null,
                currency: $currency,
            );

            $ancillaryBreakdown[] = [
                'charge_date' => $item['charge_date'] ?? $stayPeriod->checkInDate(),
                'service_code' => $item['service_code'],
                'description' => $item['description'],
                'quantity_fixed6' => $item['quantity_fixed6'],
                'unit_price_net_minor' => $item['unit_price_net_minor'],
                'net_minor' => $calc['net_minor'],
                'vat_rate_code' => $calc['vat_rate_code'],
                'vat_minor' => $calc['vat_minor'],
                'gross_minor' => $calc['gross_minor'],
            ];

            $ancNet += $calc['net_minor'];
            $ancVat += $calc['vat_minor'];
            $ancGross += $calc['gross_minor'];
        }

        return [
            'nights' => $nights,
            'currency' => $currency,
            'accommodation_net_minor' => $accommNet,
            'accommodation_vat_minor' => $accommVat,
            'accommodation_gross_minor' => $accommGross,
            'ancillary_net_minor' => $ancNet,
            'ancillary_vat_minor' => $ancVat,
            'ancillary_gross_minor' => $ancGross,
            'total_net_minor' => $accommNet + $ancNet,
            'total_vat_minor' => $accommVat + $ancVat,
            'total_gross_minor' => $accommGross + $ancGross,
            'nightly_breakdown' => $nightlyBreakdown,
            'ancillary_breakdown' => $ancillaryBreakdown,
        ];
    }

    /**
     * Calculates exact integer minor-unit totals for one folio charge line (`Brick\Math`, zero float).
     *
     * @return array{net_minor: int, vat_rate_code: string, vat_minor: int, gross_minor: int}
     */
    #[\NoDiscard]
    public function calculateChargeTotals(
        string $serviceCode,
        string $quantityFixed6,
        int $unitPriceNetMinor,
        ?string $explicitVatRateCode = null,
        string $currency = 'RUB',
    ): array {
        if (preg_match(self::QUANTITY_FIXED6_PATTERN, $quantityFixed6) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_charge_quantity',
                detail: sprintf('Quantity "%s" must match positive fixed-scale decimal numeric(18,6).', $quantityFixed6),
            );
        }

        if ($unitPriceNetMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_unit_price',
                detail: 'Unit price minor units must be >= 0.',
            );
        }

        try {
            $qty = BigDecimal::of($quantityFixed6);
            if (! $qty->isPositive()) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.invalid_charge_quantity',
                    detail: 'Charge quantity must be strictly positive.',
                );
            }

            $netMinor = BigDecimal::of($unitPriceNetMinor)
                ->multipliedBy($qty)
                ->toScale(0, RoundingMode::HalfUp)
                ->toBigInteger()
                ->toInt();
        } catch (MathException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.quote_math_overflow',
                detail: 'Charge calculation overflowed 64-bit integer minor units.',
                previous: $e,
            );
        }

        $vatCode = $this->resolveVatRateCode($serviceCode, $explicitVatRateCode);
        $vatMinor = $this->computeVatMinor($netMinor, $vatCode);

        return [
            'net_minor' => $netMinor,
            'vat_rate_code' => $vatCode->value,
            'vat_minor' => $vatMinor,
            'gross_minor' => $netMinor + $vatMinor,
        ];
    }

    /**
     * Hamilton (largest-remainder) integer minor-unit allocation with deterministic index tie-breaking.
     *
     * @param list<int> $weights
     * @return list<int>
     */
    #[\NoDiscard]
    public function allocateHamilton(int $amountMinor, array $weights): array
    {
        if ($amountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_allocation',
                detail: 'Allocation amount must be non-negative.',
            );
        }

        if ($weights === []) {
            if ($amountMinor > 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.invalid_allocation',
                    detail: 'Cannot allocate positive amount across zero weights.',
                );
            }

            return [];
        }

        $totalWeight = BigInteger::zero();
        foreach ($weights as $weight) {
            if ($weight < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.invalid_allocation',
                    detail: 'Allocation weights must be non-negative.',
                );
            }
            $totalWeight = $totalWeight->plus($weight);
        }

        if ($totalWeight->isLessThan($amountMinor)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_allocation',
                detail: 'Allocation amount exceeds total weight.',
            );
        }

        if ($amountMinor === 0) {
            return array_fill(0, count($weights), 0);
        }

        $allocations = [];
        $remainders = [];
        $remaining = $amountMinor;

        foreach ($weights as $index => $weight) {
            [$floor, $remainder] = BigInteger::of($amountMinor)
                ->multipliedBy($weight)
                ->quotientAndRemainder($totalWeight);
            $floorInt = $floor->toInt();
            $allocations[$index] = $floorInt;
            $remainders[$index] = $remainder;
            $remaining -= $floorInt;
        }

        $indices = array_keys($remainders);
        usort($indices, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: ($a <=> $b));

        for ($i = 0; $i < $remaining; ++$i) {
            $allocations[$indices[$i]]++;
        }

        return array_values($allocations);
    }

    #[\NoDiscard]
    public function resolveVatRateCode(string $serviceCode, ?string $explicitVatRateCode = null): VatRateCode
    {
        if ($explicitVatRateCode !== null && trim($explicitVatRateCode) !== '') {
            $resolved = VatRateCode::tryFrom(trim($explicitVatRateCode));
            if ($resolved === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.invalid_vat_rate_code',
                    detail: sprintf('Unsupported VAT rate code "%s".', $explicitVatRateCode),
                );
            }

            return $resolved;
        }

        $normalizedService = strtolower(trim($serviceCode));
        if ($normalizedService === 'accommodation') {
            return VatRateCode::Vat0;
        }

        if (in_array($normalizedService, self::ANCILLARY_22_SERVICES, true)) {
            return VatRateCode::Vat22;
        }

        return VatRateCode::Vat22;
    }

    #[\NoDiscard]
    public function computeVatMinor(int $netMinor, VatRateCode $vatRateCode): int
    {
        if ($netMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_net_minor',
                detail: 'Taxable net amount must be >= 0.',
            );
        }

        $numerator = match ($vatRateCode) {
            VatRateCode::Vat0, VatRateCode::Exempt149_2_26, VatRateCode::UsnNoVat => 0,
            VatRateCode::UsnVat5 => 5,
            VatRateCode::UsnVat7 => 7,
            VatRateCode::Vat10 => 10,
            VatRateCode::Vat22 => 22,
        };

        if ($numerator === 0 || $netMinor === 0) {
            return 0;
        }

        try {
            return BigDecimal::of($netMinor)
                ->multipliedBy($numerator)
                ->dividedBy(100, 0, RoundingMode::HalfUp)
                ->toBigInteger()
                ->toInt();
        } catch (MathException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.quote_math_overflow',
                detail: 'VAT calculation overflowed 64-bit integer minor units.',
                previous: $e,
            );
        }
    }

    /**
     * @param list<SeasonalRate> $seasonalRates
     */
    private function findRateForNight(
        array $seasonalRates,
        string $roomTypeId,
        string $ratePlanId,
        string $nightDate,
    ): ?SeasonalRate {
        foreach ($seasonalRates as $rate) {
            if (
                $rate->roomTypeId === $roomTypeId
                && $rate->ratePlanId === $ratePlanId
                && $rate->validPeriod->containsDate($nightDate)
            ) {
                return $rate;
            }
        }

        return null;
    }
}
