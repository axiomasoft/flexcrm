<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use FlexCrm\Modules\Sales\Domain\Money\DealTotalsCalculator;
use FlexCrm\Modules\Sales\Domain\Money\MoneyAllocator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once __DIR__.'/bootstrap.php';

final class DealMoneyVatAndAllocatorPropertyTest extends TestCase
{
    #[DataProvider('includedRates')]
    public function testVatUsesExactIncludedRate(int $amount, string $rate, int $expected): void
    {
        self::assertSame($expected, (new DealTotalsCalculator())->vat($amount, 'included', $rate));
    }

    public static function includedRates(): iterable
    {
        yield '10 million RUB at 22%' => [1_000_000_000, 'vat_22', 180_327_869];
        yield [110, 'vat_10', 10];
        yield [107, 'vat_7', 7];
        yield [105, 'vat_5', 5];
        yield [100, 'vat_0', 0];
        yield [100, 'no_vat', 0];
    }

    public function testTenThousandCartsConserveDiscountAndPrioritizeExactRemainders(): void
    {
        $random = new Randomizer(new Mt19937(42));
        $allocator = new MoneyAllocator();
        for ($cart = 0; $cart < 10_000; $cart++) {
            $lines = [];
            $weight = 0;
            for ($i = 0, $size = $random->getInt(1, 10); $i < $size; $i++) {
                $line = $random->getInt(0, 1000);
                $weight += $line;
                $lines[] = ['weight' => $line, 'sort_order' => $random->getInt(0, 5)];
            }
            $discount = $random->getInt(0, $weight);
            $allocation = $allocator->allocate($discount, $lines);
            self::assertSame($discount, array_sum($allocation));
            if ($weight === 0) {
                continue;
            }
            $ranked = [];
            foreach ($lines as $i => $line) {
                $scaled = $discount * $line['weight'];
                $floor = intdiv($scaled, $weight);
                $ranked[] = [-($scaled % $weight), $line['sort_order'], $i, $allocation[$i] - $floor];
            }
            sort($ranked);
            $extras = array_column($ranked, 3);
            self::assertSame([...array_fill(0, array_sum($extras), 1), ...array_fill(0, count($extras) - array_sum($extras), 0)], $extras);
        }
    }

    public function testEqualRemaindersUseSortOrderBeforeInputOrder(): void
    {
        self::assertSame([0, 1], (new MoneyAllocator())->allocate(1, [
            ['weight' => 5, 'sort_order' => 2],
            ['weight' => 5, 'sort_order' => 1],
        ]));
    }

    public function testLargeProductsDoNotOverflowAllocation(): void
    {
        self::assertSame([PHP_INT_MAX - 1, 1], (new MoneyAllocator())->allocate(PHP_INT_MAX, [
            ['weight' => PHP_INT_MAX - 1, 'sort_order' => 1], ['weight' => 1, 'sort_order' => 2],
        ]));
    }

    public function testLineRoundingAfterBothDiscounts(): void
    {
        $totals = (new DealTotalsCalculator())->calculate('RUB', [[
            'name' => 'Service', 'quantity' => '2.5000', 'unit_price_minor' => '1001',
            'discount_type' => 'percent', 'discount_bps' => 1000, 'tax_mode' => 'included', 'tax_rate_code' => 'vat_22',
        ]], 'fixed', 0, 100);
        self::assertSame(2503, $totals->subtotalMinor);
        self::assertSame(350, $totals->discountTotalMinor);
        self::assertSame(388, $totals->taxTotalMinor);
        self::assertSame(2153, $totals->amountMinor);
        self::assertSame(1765, $totals->lines[0]['line_net_minor']);
    }

    public function testFixedDiscountCannotExceedRemainingSubtotal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DealTotalsCalculator())->calculate('RUB', [], 'fixed', 0, 1);
    }

    public function testFxUsesCurrencyScalesAndHalfUpRounding(): void
    {
        self::assertSame(63, (new DealTotalsCalculator())->convertCurrency(125, 'JPY', 'KWD', '0.00050000'));
    }
}
