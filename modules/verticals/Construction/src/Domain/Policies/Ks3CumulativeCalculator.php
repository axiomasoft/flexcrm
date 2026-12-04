<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Policies;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Events\Finance\VatRateCode;

/**
 * Exact KS-3 cumulative totals and Hamilton largest-remainder VAT allocator
 * using `Brick\Math\BigRational` / `BigDecimal` / `BigInteger` (strictly zero float).
 */
final readonly class Ks3CumulativeCalculator
{
    public static function vatRateBps(VatRateCode $vatRateCode): int
    {
        return match ($vatRateCode) {
            VatRateCode::Vat22 => 2200,
            VatRateCode::Vat10 => 1000,
            VatRateCode::UsnVat7 => 700,
            VatRateCode::UsnVat5 => 500,
            VatRateCode::Vat0, VatRateCode::Exempt149_2_26, VatRateCode::UsnNoVat => 0,
        };
    }

    /**
     * Computes exact line net minor from `quantityFixed6` and `unitPriceNetMinor` using HALF_UP.
     */
    #[\NoDiscard]
    public function computeLineNetMinor(string $quantityFixed6, int $unitPriceNetMinor): int
    {
        if ($unitPriceNetMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.negative_unit_price',
                detail: 'Unit price net minor cannot be negative.',
            );
        }

        $qty = BigDecimal::of($quantityFixed6);
        if ($qty->isNegativeOrZero()) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.non_positive_quantity',
                detail: 'Line quantity must be strictly positive.',
            );
        }

        return $qty->multipliedBy($unitPriceNetMinor)
            ->toScale(0, RoundingMode::HalfUp)
            ->toBigInteger()
            ->toInt();
    }

    /**
     * Distributes total VAT across lines by the Hamilton largest-remainder method so that
     * `SUM(line_vat_minor) === round(SUM(line_net_minor) * vatRateBps / 10000)` to the exact kopeck.
     *
     * @param list<int> $lineNetMinors
     * @return array{
     *   total_net_minor: int,
     *   total_vat_minor: int,
     *   total_gross_minor: int,
     *   line_vat_minors: list<int>,
     *   line_gross_minors: list<int>
     * }
     */
    #[\NoDiscard]
    public function allocateVatHamilton(array $lineNetMinors, int $vatRateBps = 2200): array
    {
        if ($lineNetMinors === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.empty_ks2_lines',
                detail: 'At least one KS-2 line is required for VAT allocation.',
            );
        }

        if ($vatRateBps < 0 || $vatRateBps > 10000) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_vat_bps',
                detail: 'VAT basis points must be between 0 and 10000.',
            );
        }

        $totalNet = BigInteger::zero();
        foreach ($lineNetMinors as $idx => $netMinor) {
            if ($netMinor < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'construction.negative_line_net',
                    detail: sprintf('Line %d net minor cannot be negative.', $idx + 1),
                );
            }
            $totalNet = $totalNet->plus($netMinor);
        }

        $rate = BigRational::of($vatRateBps)->dividedBy(10000);
        $targetTotalVat = $rate->getNumerator()
            ->multipliedBy($totalNet)
            ->dividedBy($rate->getDenominator(), RoundingMode::HalfUp);

        $floors = [];
        $remainders = [];
        $sumFloors = BigInteger::zero();

        foreach ($lineNetMinors as $idx => $netMinor) {
            $exact = BigRational::of($netMinor)->multipliedBy($rate);
            $floor = $exact->getNumerator()->dividedBy($exact->getDenominator(), RoundingMode::Floor);
            $remainder = $exact->minus($floor);
            $floors[$idx] = $floor;
            $remainders[] = ['idx' => $idx, 'remainder' => $remainder];
            $sumFloors = $sumFloors->plus($floor);
        }

        $delta = $targetTotalVat->minus($sumFloors)->toInt();
        if ($delta > 0) {
            usort($remainders, static function (array $a, array $b): int {
                $cmp = $b['remainder']->compareTo($a['remainder']);

                return $cmp !== 0 ? $cmp : ($a['idx'] <=> $b['idx']);
            });
            for ($i = 0; $i < $delta; ++$i) {
                $idx = $remainders[$i]['idx'];
                $floors[$idx] = $floors[$idx]->plus(1);
            }
        } elseif ($delta < 0) {
            usort($remainders, static function (array $a, array $b): int {
                $cmp = $a['remainder']->compareTo($b['remainder']);

                return $cmp !== 0 ? $cmp : ($a['idx'] <=> $b['idx']);
            });
            $toSubtract = -$delta;
            for ($i = 0; $i < $toSubtract; ++$i) {
                $idx = $remainders[$i]['idx'];
                if ($floors[$idx]->isPositive()) {
                    $floors[$idx] = $floors[$idx]->minus(1);
                }
            }
        }

        $lineVatMinors = [];
        $lineGrossMinors = [];
        foreach ($lineNetMinors as $idx => $netMinor) {
            $vat = $floors[$idx]->toInt();
            $lineVatMinors[] = $vat;
            $lineGrossMinors[] = $netMinor + $vat;
        }

        $totalNetInt = $totalNet->toInt();
        $totalVatInt = $targetTotalVat->toInt();

        return [
            'total_net_minor' => $totalNetInt,
            'total_vat_minor' => $totalVatInt,
            'total_gross_minor' => $totalNetInt + $totalVatInt,
            'line_vat_minors' => $lineVatMinors,
            'line_gross_minors' => $lineGrossMinors,
        ];
    }

    /**
     * Calculates KS-3 certificate totals (since start, YTD, and period net/VAT/gross)
     * with exact `BigRational` arithmetic and optional Hamilton VAT distribution over period lines.
     *
     * @param list<int> $periodLineNetMinors
     * @return array{
     *   vat_rate_bps: int,
     *   period_net_minor: int,
     *   period_vat_minor: int,
     *   period_gross_minor: int,
     *   cumulative_since_start_minor: int,
     *   cumulative_ytd_minor: int,
     *   line_vat_minors: list<int>
     * }
     */
    #[\NoDiscard]
    public function calculate(
        array $periodLineNetMinors,
        int $previousSinceStartNetMinor = 0,
        int $previousYtdNetMinor = 0,
        int $vatRateBps = 2200,
    ): array {
        if ($previousSinceStartNetMinor < 0 || $previousYtdNetMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.negative_cumulative_total',
                detail: 'Previous KS-3 cumulative totals cannot be negative.',
            );
        }

        if ($previousYtdNetMinor > $previousSinceStartNetMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_ytd_cumulative',
                detail: 'Previous YTD cumulative total cannot exceed cumulative total since start of work.',
            );
        }

        $allocated = $this->allocateVatHamilton($periodLineNetMinors, $vatRateBps);
        $periodNet = BigInteger::of($allocated['total_net_minor']);
        $cumSinceStart = $periodNet->plus($previousSinceStartNetMinor)->toInt();
        $cumYtd = $periodNet->plus($previousYtdNetMinor)->toInt();

        return [
            'vat_rate_bps' => $vatRateBps,
            'period_net_minor' => $allocated['total_net_minor'],
            'period_vat_minor' => $allocated['total_vat_minor'],
            'period_gross_minor' => $allocated['total_gross_minor'],
            'cumulative_since_start_minor' => $cumSinceStart,
            'cumulative_ytd_minor' => $cumYtd,
            'line_vat_minors' => $allocated['line_vat_minors'],
        ];
    }
}
