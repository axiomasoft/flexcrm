<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Smeta;

use DateTimeImmutable;
use InvalidArgumentException;

final class KaQuoteFreshnessPolicy
{
    public function isFresh(string $quoteDate, string $estimateDate, bool $isSpecialStatusPp223 = false): bool
    {
        $quote = $this->date($quoteDate);
        $estimate = $this->date($estimateDate);
        $months = $isSpecialStatusPp223 && $estimateDate <= '2026-12-31' ? 12 : 6;
        $month = $estimate->modify('first day of this month')->modify("-$months months");
        $cutoff = $month->setDate((int) $month->format('Y'), (int) $month->format('m'),
            min((int) $estimate->format('d'), (int) $month->format('t')));

        return $quote >= $cutoff && $quote <= $estimate;
    }

    private function date(string $date): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Expected an ISO calendar date.');
        }
        return $parsed;
    }
}
