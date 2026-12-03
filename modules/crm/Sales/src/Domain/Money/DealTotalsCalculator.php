<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Money\MoneyAmount;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Sales\Contracts\DealTotalsDto;
use InvalidArgumentException;

final readonly class DealTotalsCalculator
{
    public function __construct(private MoneyAllocator $allocator = new MoneyAllocator()) {}

    /** @param list<array<string, mixed>> $items */
    public function calculate(string $currency, array $items, string $discountType = 'none', int $bps = 0, int $fixed = 0): DealTotalsDto
    {
        $currency = MoneyAmount::zero($currency)->currency;
        $subtotal = BigInteger::zero();
        $lineDiscount = BigInteger::zero();
        $lines = [];
        $weights = [];
        foreach ($items as $index => $item) {
            $line = $this->priceLine($currency, $item, $index);
            $subtotal = $subtotal->plus($line['gross']);
            $lineDiscount = $lineDiscount->plus($line['discount']);
            $weights[] = ['weight' => $line['gross'] - $line['discount'], 'sort_order' => $line['sort_order']];
            $lines[] = $line['fields'];
        }
        $document = $this->discount($subtotal->minus($lineDiscount), $discountType, $bps, $fixed);
        $allocations = $this->allocator->allocate($document, $weights);
        $tax = BigInteger::zero();
        $total = BigInteger::zero();
        foreach ($lines as $index => &$line) {
            $taxable = $weights[$index]['weight'] - $allocations[$index];
            $lineTax = $this->vat($taxable, (string) $line['tax_mode'], (string) $line['tax_rate_code']);
            $included = $line['tax_mode'] === 'included';
            $line['allocated_doc_disc_minor'] = $allocations[$index];
            $line['line_net_minor'] = $included ? $taxable - $lineTax : $taxable;
            $line['line_tax_minor'] = $lineTax;
            $line['line_total_minor'] = BigInteger::of($line['line_net_minor'])->plus($lineTax)->toInt();
            $tax = $tax->plus($lineTax);
            $total = $total->plus($line['line_total_minor']);
        }

        return new DealTotalsDto($currency, $subtotal->toInt(), $document, $lineDiscount->plus($document)->toInt(), $tax->toInt(), $total->toInt(), $lines);
    }

    public function vat(int $minor, string $mode, string $rate): int
    {
        $percentage = match ($rate) {
            'vat_22' => 22, 'vat_10' => 10, 'vat_7' => 7, 'vat_5' => 5,
            'vat_0', 'no_vat' => 0,
            default => throw new InvalidArgumentException('Unsupported VAT rate.'),
        };
        $divisor = match ($mode) {
            'included' => 100 + $percentage,
            'excluded', 'none' => 100,
            default => throw new InvalidArgumentException('Unsupported VAT mode.'),
        };

        return $mode === 'none' ? 0
            : BigInteger::of($minor)->multipliedBy($percentage)->dividedBy($divisor, RoundingMode::HalfUp)->toInt();
    }

    public function convertCurrency(int $amount, string $from, string $to, string $rate): int
    {
        $fromScale = MoneyAmount::scaleForCurrency($from);
        $toScale = MoneyAmount::scaleForCurrency($to);

        return BigDecimal::ofUnscaledValue($amount, $fromScale)
            ->multipliedBy(ZeroFloatAssertion::parseExactDecimal($rate, 8, 'fx_rate'))
            ->toScale($toScale, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    private function discount(BigInteger $gross, string $type, int $bps, int $fixed): int
    {
        $value = match (true) {
            $type === 'none' && $bps === 0 && $fixed === 0 => 0,
            $type === 'percent' && $bps > 0 && $bps <= 10000 && $fixed === 0 =>
                $gross->multipliedBy($bps)->dividedBy(10000, RoundingMode::HalfUp)->toInt(),
            $type === 'fixed' && $bps === 0 && $fixed >= 0 && !$gross->isLessThan($fixed) => $fixed,
            default => throw new InvalidArgumentException('Invalid deal discount.'),
        };

        return $value;
    }

    /** @param array<string, mixed> $item
     * @return array{gross: int, discount: int, sort_order: int, fields: array<string, int|string|null>}
     */
    private function priceLine(string $currency, array $item, int $index): array
    {
        $quantity = ZeroFloatAssertion::parseExactDecimal($item['quantity'] ?? null, 4, 'quantity');
        $price = ZeroFloatAssertion::parseMinorUnitsInt($item['unit_price_minor'] ?? null);
        $type = $item['discount_type'] ?? 'none';
        $bps = $item['discount_bps'] ?? 0;
        $fixed = ZeroFloatAssertion::parseMinorUnitsInt($item['discount_minor'] ?? 0);
        $order = $item['sort_order'] ?? $index;
        $name = $item['name'] ?? null;
        if (!$quantity->isPositive() || $quantity->getUnscaledValue()->isGreaterThan('999999999999999999')
            || $price < 0 || !is_int($order) || !is_int($bps) || !is_string($type)
            || !is_string($name) || trim($name) === '' || ($item['currency'] ?? $currency) !== $currency) {
            throw new InvalidArgumentException('Invalid deal item.');
        }
        $gross = $quantity->multipliedBy($price)->toScale(0, RoundingMode::HalfUp)->toBigInteger();
        $discount = $this->discount($gross, $type, $bps, $fixed);

        return ['gross' => $gross->toInt(), 'discount' => $discount, 'sort_order' => $order, 'fields' => [
            'name' => $name, 'quantity' => (string) $quantity, 'unit_price_minor' => $price, 'currency' => $currency,
            'discount_type' => $type, 'discount_bps' => $bps, 'discount_minor' => $type === 'fixed' ? $discount : 0,
            'tax_mode' => $this->optionalString($item, 'tax_mode') ?? 'none',
            'tax_rate_code' => $this->optionalString($item, 'tax_rate_code') ?? 'no_vat',
            'product_ref' => $this->optionalString($item, 'product_ref'),
            'quote_line_key' => $this->optionalString($item, 'quote_line_key'),
            'sku' => $this->optionalString($item, 'sku'),
            'unit_code' => $this->optionalString($item, 'unit_code'),
            'sort_order' => $order,
        ]];
    }

    /** @param array<string, mixed> $item */
    private function optionalString(array $item, string $key): ?string
    {
        $value = $item[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new InvalidArgumentException('Invalid deal item field '.$key.'.');
        }

        return $value;
    }
}
