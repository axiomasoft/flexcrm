<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Tax;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class Transition2025To2026Policy
{
    public function __construct(private RuVatCalculator $vat) {}

    /** @return array{surcharge: int, advanceVat: int, supplyVat: int} */
    public function variantA(int $advanceGrossMinor, DateTimeImmutable $surchargeTaxPoint): array
    {
        if ($advanceGrossMinor < 0 || RuVatCalculator::localDate($surchargeTaxPoint) < '2026-01-01') {
            throw new InvalidArgumentException('Variant A requires a nonnegative 2025 advance and a surcharge in 2026 or later.');
        }
        $advance = $this->vat->split($advanceGrossMinor, RuVatRate::Standard20, true);
        $supply = $this->vat->split($advance['net'], RuVatRate::Standard22, false);

        return ['surcharge' => $supply['vat'] - $advance['vat'], 'advanceVat' => $advance['vat'], 'supplyVat' => $supply['vat']];
    }

    /** @return list<array{net: int, vat: int, gross: int}> */
    public function variantB(int $annualGrossMinor): array
    {
        if ($annualGrossMinor < 0) {
            throw new InvalidArgumentException('Variant B requires a nonnegative annual gross amount.');
        }
        $monthlyGross = intdiv($annualGrossMinor, 12);
        $monthly = $this->vat->split($monthlyGross, RuVatRate::Standard22, true);
        $annual = $this->vat->split($annualGrossMinor, RuVatRate::Standard22, true);
        $lastGross = $annualGrossMinor - $monthlyGross * 11;
        $lastVat = BigInteger::of($annual['vat'])->minus(BigInteger::of($monthly['vat'])->multipliedBy(11))->toInt();
        if ($lastVat < 0 || $lastVat > $lastGross) {
            // A tiny contract can concentrate more than one month of VAT in the final month.
            // Cumulative allocation keeps each month between zero and its consideration.
            $periods = [];
            $previousVat = 0;
            for ($month = 1; $month <= 12; $month++) {
                $gross = $month === 12 ? $lastGross : $monthlyGross;
                $cumulativeVat = $this->vat->split($month === 12 ? $annualGrossMinor : $monthlyGross * $month, RuVatRate::Standard22, true)['vat'];
                $vat = $cumulativeVat - $previousVat;
                $periods[] = ['net' => $gross - $vat, 'vat' => $vat, 'gross' => $gross];
                $previousVat = $cumulativeVat;
            }

            return $periods;
        }

        return [...array_fill(0, 11, $monthly), ['net' => $lastGross - $lastVat, 'vat' => $lastVat, 'gross' => $lastGross]];
    }
}
