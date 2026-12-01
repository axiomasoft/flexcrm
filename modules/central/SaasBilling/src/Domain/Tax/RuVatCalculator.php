<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain\Tax;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class RuVatCalculator
{
    /** @return array{net: int, vat: int, gross: int} */
    public function split(int $amountMinor, RuVatRate $rate, bool $inclusive): array
    {
        $vat = $this->fraction($amountMinor, $rate->value, 10_000 + ($inclusive ? $rate->value : 0));

        return [
            'net' => $inclusive ? BigInteger::of($amountMinor)->minus($vat)->toInt() : $amountMinor,
            'vat' => $vat,
            'gross' => $inclusive ? $amountMinor : BigInteger::of($amountMinor)->plus($vat)->toInt(),
        ];
    }

    public function fraction(int $amountMinor, int $numerator, int $denominator): int
    {
        return BigInteger::of($amountMinor)->multipliedBy($numerator)
            ->dividedBy($denominator, RoundingMode::HalfUp)->toInt();
    }

    /**
     * Calculates the threshold band for an explicitly enrolled USN seller.
     * The seller profile records the elected regime and its effective period.
     */
    public function usnThresholdRegime(int $revenueMinor, int $year): RuTaxRegime
    {
        if ($revenueMinor < 0 || $year < 2026 || $year > 2029) {
            throw new InvalidArgumentException('Unsupported USN threshold inputs.');
        }
        if ($revenueMinor <= 2_000_000_000) {
            return RuTaxRegime::UsnExempt;
        }
        [$fiveMaximum, $sevenMaximum] = match ($year) {
            2026 => [27_250_000_000, 49_050_000_000],
            2027 => [28_825_000_000, 51_885_000_000],
            default => throw new InvalidArgumentException('Special USN rate limits are unavailable for this year.'),
        };

        return match (true) {
            $revenueMinor <= $fiveMaximum => RuTaxRegime::UsnVat5,
            $revenueMinor <= $sevenMaximum => RuTaxRegime::UsnVat7,
            default => RuTaxRegime::Standard,
        };
    }

    public function usnThresholdEffectiveFrom(RuTaxRegime $regime, DateTimeImmutable $breachedAt): DateTimeImmutable
    {
        $month = $breachedAt->setTimezone(new DateTimeZone('Europe/Moscow'))->modify('first day of this month')->setTime(0, 0);

        return $regime === RuTaxRegime::Standard ? $month : $month->modify('+1 month');
    }

    /** @return array{account: string, vat: int}|null */
    public function reducedRateAdvanceDeduction(int $offsetMinor, int $originalAdvanceMinor, RuVatRate $originalRate): ?array
    {
        if ($offsetMinor < 0 || $originalAdvanceMinor < $offsetMinor) {
            throw new InvalidArgumentException('The advance offset must be within the original advance.');
        }
        $account = $originalRate->advanceDeductionAccount();
        if ($account === null) {
            return null;
        }

        return ['account' => $account, 'vat' => $this->split($offsetMinor, $originalRate, true)['vat']];
    }

    public function mayLeaveSpecialUsnRate(DateTimeImmutable $firstQuarter, DateTimeImmutable $targetQuarter, bool $firstSpecialElection): bool
    {
        $first = self::localDate($firstQuarter);
        $target = self::localDate($targetQuarter);
        foreach ([$first, $target] as $quarter) {
            if (preg_match('/\A\d{4}-(?:01|04|07|10)-01\z/', $quarter) !== 1) {
                throw new InvalidArgumentException('USN elections must be effective at the start of a quarter.');
            }
        }
        $months = ((int) substr($target, 0, 4) - (int) substr($first, 0, 4)) * 12
            + (int) substr($target, 5, 2) - (int) substr($first, 5, 2);
        $quarters = intdiv($months, 3);

        return $quarters >= 12 || ($firstSpecialElection && $first >= '2026-01-01' && $quarters >= 1 && $quarters < 4);
    }

    public static function localDate(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d');
    }

    public function rateAt(RuTaxRegime $regime, DateTimeImmutable $taxPoint, bool $softwareRegistryExempt): RuVatRate
    {
        if ($softwareRegistryExempt) {
            return RuVatRate::Exempt;
        }

        return match ($regime) {
            RuTaxRegime::Standard => self::localDate($taxPoint) < '2026-01-01'
                ? RuVatRate::Standard20 : RuVatRate::Standard22,
            RuTaxRegime::UsnExempt => RuVatRate::Exempt,
            RuTaxRegime::UsnVat5 => RuVatRate::Usn5,
            RuTaxRegime::UsnVat7 => RuVatRate::Usn7,
        };
    }

    public static function parseTaxPoint(string $point): DateTimeImmutable
    {
        $format = match (true) {
            preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $point) === 1 => '!Y-m-d',
            preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{1,6}(?:Z|[+-]\d{2}:\d{2})\z/', $point) === 1 => '!Y-m-d\TH:i:s.uP',
            preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z/', $point) === 1 => '!Y-m-d\TH:i:sP',
            default => throw new InvalidArgumentException('The frozen tax point is invalid.'),
        };
        $date = DateTimeImmutable::createFromFormat($format, $point, new DateTimeZone('Europe/Moscow'));
        if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('The frozen tax point is invalid.');
        }

        return $date;
    }
}
