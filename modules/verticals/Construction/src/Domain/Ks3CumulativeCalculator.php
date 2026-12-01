<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class Ks3CumulativeCalculator
{
    public function calculate(
        int $periodExclVatMinor,
        int $previousSinceStartExclVatMinor = 0,
        int $previousSinceYearExclVatMinor = 0,
        int $vatRateBps = 2200,
        int $retentionBps = 0,
        int $advanceOffsetBps = 0,
        int $gcFeeBps = 0,
    ): array {
        if (min($periodExclVatMinor, $previousSinceStartExclVatMinor, $previousSinceYearExclVatMinor) < 0
            || $previousSinceYearExclVatMinor > $previousSinceStartExclVatMinor
            || !in_array($vatRateBps, [0, 500, 700, 1000, 2000, 2200], true)
            || min($retentionBps, $advanceOffsetBps, $gcFeeBps) < 0
            || max($retentionBps, $advanceOffsetBps, $gcFeeBps) > 10_000
            || $retentionBps + $advanceOffsetBps + $gcFeeBps > 10_000) {
            throw new InvalidArgumentException('Invalid KS-3 amounts or basis points.');
        }

        $period = BigInteger::of($periodExclVatMinor);
        $vat = self::portion($period, $vatRateBps);
        $gross = $period->plus($vat);
        $retention = self::portion($gross, $retentionBps);
        $advance = self::portion($gross, $advanceOffsetBps);
        $fee = self::portion($gross, $gcFeeBps);

        return [
            'vat_rate_bps' => $vatRateBps,
            'period_excl_vat_minor' => $periodExclVatMinor,
            'period_vat_minor' => $vat->toInt(),
            'period_incl_vat_minor' => $gross->toInt(),
            'cum_since_start_excl_vat_minor' => $period->plus($previousSinceStartExclVatMinor)->toInt(),
            'cum_since_year_excl_vat_minor' => $period->plus($previousSinceYearExclVatMinor)->toInt(),
            'retention_minor' => $retention->toInt(),
            'advance_offset_minor' => $advance->toInt(),
            'gc_fee_minor' => $fee->toInt(),
            'net_payable_minor' => $gross->minus($retention)->minus($advance)->minus($fee)->toInt(),
        ];
    }

    private static function portion(BigInteger $amount, int $bps): BigInteger
    {
        return $amount->multipliedBy($bps)->dividedBy(10_000, RoundingMode::HalfUp);
    }
}
