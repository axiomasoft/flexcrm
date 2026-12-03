<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Money;

use Brick\Math\BigInteger;
use InvalidArgumentException;

final class MoneyAllocator
{
    /**
     * Floor to largest remainder, preserving input indices in the result.
     *
     * @param list<array{weight: int, sort_order: int}> $lines
     * @return list<int>
     */
    public function allocate(int $amount, array $lines): array
    {
        $total = BigInteger::zero();
        foreach ($lines as $line) {
            if ($line['weight'] < 0) {
                throw new InvalidArgumentException('Allocation weights must be nonnegative.');
            }
            $total = $total->plus($line['weight']);
        }
        if ($amount < 0 || $total->isLessThan($amount)) {
            throw new InvalidArgumentException('Discount exceeds the amount available for allocation.');
        }
        if ($amount === 0) {
            return array_fill(0, count($lines), 0);
        }

        $allocations = [];
        $remainders = [];
        $left = $amount;
        foreach ($lines as $i => $line) {
            [$floor, $remainder] = BigInteger::of($amount)->multipliedBy($line['weight'])->quotientAndRemainder($total);
            $allocations[] = $floor->toInt();
            $remainders[$i] = $remainder;
            $left -= $allocations[$i];
        }
        $indices = array_keys($remainders);
        usort($indices, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a])
            ?: ($lines[$a]['sort_order'] <=> $lines[$b]['sort_order'])
            ?: ($a <=> $b));
        for ($i = 0; $i < $left; $i++) {
            $allocations[$indices[$i]]++;
        }

        return $allocations;
    }
}
