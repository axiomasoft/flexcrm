<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Money\MoneyAmount;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MoneyAmountTest extends TestCase
{
    public function test_constructs_and_computes_exact_arithmetic_across_currencies(): void
    {
        $a = MoneyAmount::fromDecimal('1000.00', 'RUB');
        $b = MoneyAmount::ofMinor(22000, 'rub');
        $sum = $a->plus($b);

        $this->assertSame(122000, $sum->minorUnits());
        $this->assertSame('RUB', $sum->currency());
        $this->assertSame(2, $sum->scale());
        $this->assertSame('1220.00', $sum->toDecimalString());
        $this->assertSame('1220.00 RUB', (string) $sum);
        $this->assertSame(100000, $sum->minus($b)->minorUnits());

        // Zero-decimal currency (JPY) and three-decimal currency (BHD)
        $jpy = MoneyAmount::fromDecimal('1500', 'JPY');
        $this->assertSame(0, $jpy->scale());
        $this->assertSame(1500, $jpy->minorUnits());
        $this->assertSame('1500', $jpy->toDecimalString());

        $bhd = MoneyAmount::fromDecimal('12.345', 'BHD');
        $this->assertSame(3, $bhd->scale());
        $this->assertSame(12345, $bhd->minorUnits());
        $this->assertSame('12.345', $bhd->toDecimalString());
    }

    public function test_exact_percentage_included_tax_and_multiplication_avoid_float_drift(): void
    {
        // Classic 0.1 + 0.2 or 19.99 * 100 float traps remain exact
        $tricky = MoneyAmount::fromDecimal('19.99', 'USD')->multipliedBy('100');
        $this->assertSame(199900, $tricky->minorUnits());

        // 1220.00 RUB gross containing 22% (2200 bps) VAT -> 220.00 RUB VAT
        $gross = MoneyAmount::fromDecimal('1220.00', 'RUB');
        $vat = $gross->includedPartBps(2200);
        $this->assertSame('220.00', $vat->toDecimalString());

        // 1000.00 RUB + 22% (2200 bps) -> 220.00 RUB
        $net = MoneyAmount::fromDecimal('1000.00', 'RUB');
        $this->assertSame('220.00', $net->percentageBps(2200)->toDecimalString());

        // Fractional multiplication with explicit rounding mode
        $discounted = MoneyAmount::fromDecimal('10.01', 'USD')->multipliedBy('0.333', RoundingMode::HalfUp);
        $this->assertSame('3.33', $discounted->toDecimalString());
    }

    public function test_high_precision_above_ieee754_53_bit_mantissa_stays_exact(): void
    {
        // 2^53 = 9007199254740992 -> minor units > 2^53 stay bit-exact under signed 64-bit ints + brick/math
        $large = MoneyAmount::fromDecimal('90071992547409.93', 'RUB');
        $plusOneMinor = $large->plus(MoneyAmount::ofMinor(1, 'RUB'));

        $this->assertSame('90071992547409.93', $large->toDecimalString());
        $this->assertSame('90071992547409.94', $plusOneMinor->toDecimalString());
        $this->assertTrue($plusOneMinor->compareTo($large) > 0);
        $this->assertFalse($large->equals($plusOneMinor));
    }

    public function test_allocate_preserves_exact_total_for_positive_and_negative_amounts(): void
    {
        $total = MoneyAmount::fromDecimal('100.00', 'EUR');
        $parts = $total->allocate([1, 1, 1]);

        $this->assertCount(3, $parts);
        $this->assertSame(3334, $parts[0]->minorUnits());
        $this->assertSame(3333, $parts[1]->minorUnits());
        $this->assertSame(3333, $parts[2]->minorUnits());

        $recombined = $parts[0]->plus($parts[1])->plus($parts[2]);
        $this->assertTrue($recombined->equals($total));

        $negTotal = $total->negate();
        $this->assertTrue($negTotal->isNegative());
        $this->assertFalse($negTotal->isPositive());
        $this->assertTrue(MoneyAmount::zero('EUR')->isZero());

        $negParts = $negTotal->allocate([1, 1, 1]);
        $this->assertTrue($negParts[0]->plus($negParts[1])->plus($negParts[2])->equals($negTotal));
    }

    public function test_rejects_excess_fraction_digits_without_silent_rounding(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyAmount::fromDecimal('10.123', 'RUB');
    }

    public function test_rejects_currency_mismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyAmount::zero('RUB')->plus(MoneyAmount::zero('USD'));
    }

    public function test_rejects_64_bit_integer_overflow_on_addition(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyAmount::ofMinor(PHP_INT_MAX, 'RUB')->plus(MoneyAmount::ofMinor(1, 'RUB'));
    }

    public function test_float_arguments_are_rejected_even_for_weakly_typed_callers(): void
    {
        $amount = MoneyAmount::ofMinor('9007199254740993', 'USD');
        $this->assertSame(9007199254740993, $amount->minorUnits());

        // Reflection invokes the methods with PHP's weak scalar calling convention.
        foreach ([
            [new \ReflectionMethod(MoneyAmount::class, 'ofMinor'), null, [3.75, 'USD']],
            [new \ReflectionMethod(MoneyAmount::class, 'multipliedBy'), $amount, [2.0]],
        ] as [$method, $object, $arguments]) {
            try {
                $method->invokeArgs($object, $arguments);
                $this->fail('Expected rejection before float coercion.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Floating-point values are forbidden', $e->getMessage());
            }
        }
    }

    public function test_zero_float_assertion_rejects_float_inputs_and_nested_floats(): void
    {
        try {
            ZeroFloatAssertion::assertNoFloat(12.34, 'unit_price');
            $this->fail('Expected InvalidArgumentException for scalar float.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            ZeroFloatAssertion::assertNoFloatsRecursive([
                'lines' => [
                    ['amount' => '100.00'],
                    ['discount' => 0.15],
                ],
            ]);
            $this->fail('Expected InvalidArgumentException for nested float.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $parsed = ZeroFloatAssertion::parseMinorUnitsInt('9007199254740993');
        $this->assertSame(9007199254740993, $parsed);
    }
}
