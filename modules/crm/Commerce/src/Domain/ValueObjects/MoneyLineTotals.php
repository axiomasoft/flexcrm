<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\ValueObjects;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use InvalidArgumentException;

/**
 * Exact monetary line/document totals (`netMinor + vatMinor === grossMinor`) computed strictly
 * via `Brick\Math\BigDecimal` (`RoundingMode::HalfUp`) and Hamilton largest-remainder allocation.
 */
final readonly class MoneyLineTotals
{
    public string $currency;

    public function __construct(
        public int $netMinor,
        public int $vatMinor,
        public int $grossMinor,
        string $currency = 'RUB',
    ) {
        $normalizedCurrency = strtoupper(trim($currency));
        if (preg_match('/\A[A-Z]{3}\z/', $normalizedCurrency) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Invalid ISO 4217 currency code "%s".', $currency),
            );
        }

        if ($netMinor < 0 || $vatMinor < 0 || $grossMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Monetary totals (net, vat, gross) must be non-negative.',
            );
        }

        if (! BigInteger::of($netMinor)->plus($vatMinor)->isEqualTo($grossMinor)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf(
                    'Monetary invariant violated: net(%d) + vat(%d) !== gross(%d).',
                    $netMinor,
                    $vatMinor,
                    $grossMinor,
                ),
            );
        }

        $this->currency = $normalizedCurrency;
    }

    public static function zero(string $currency = 'RUB'): self
    {
        return new self(0, 0, 0, $currency);
    }

    public static function fromComponents(int $netMinor, int $vatMinor, int $grossMinor, string $currency = 'RUB'): self
    {
        return new self($netMinor, $vatMinor, $grossMinor, $currency);
    }

    #[\NoDiscard]
    public static function fromQuantityAndUnitPrice(
        string $qtyFixed6,
        int $unitMinor,
        RationalVatRate $vatRate,
        int $lineDiscountMinor = 0,
        string $currency = 'RUB',
    ): self {
        if ($unitMinor < 0 || $lineDiscountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Unit price and line discount must be non-negative minor units.',
            );
        }

        try {
            $qty = ZeroFloatAssertion::parseExactDecimal($qtyFixed6, 6, 'qty_fixed6');
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: $e->getMessage(),
                previous: $e,
            );
        }

        if (! $qty->isPositive()) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Line quantity qty_fixed6 must be strictly positive.',
            );
        }

        try {
            $grossBase = BigDecimal::of($unitMinor)
                ->multipliedBy($qty)
                ->toScale(0, RoundingMode::HalfUp)
                ->toBigInteger();
            $discountedBase = $grossBase->minus($lineDiscountMinor)->toInt();
        } catch (MathException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Line subtotal calculation overflowed 64-bit integer range.',
                previous: $e,
            );
        }

        if ($discountedBase < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Line discount cannot exceed line gross subtotal.',
            );
        }

        return $vatRate->computeLineTotals($discountedBase, $currency);
    }

    /**
     * Hamilton (largest remainder) integer minor-unit allocator with deterministic tie-breaking.
     *
     * @param  list<array{weight: int, sort_order: int}>  $lines
     * @return list<int>
     */
    #[\NoDiscard]
    public static function allocateDiscountHamilton(int $amountMinor, array $lines): array
    {
        if ($amountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Allocation amount must be non-negative.',
            );
        }

        if ($lines === []) {
            if ($amountMinor > 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: 'Cannot allocate a positive discount across zero lines.',
                );
            }

            return [];
        }

        $totalWeight = BigInteger::zero();
        foreach ($lines as $line) {
            if ($line['weight'] < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: 'Allocation line weights must be non-negative.',
                );
            }
            $totalWeight = $totalWeight->plus($line['weight']);
        }

        if ($totalWeight->isLessThan($amountMinor)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Document discount exceeds total allocatable line weight.',
            );
        }

        if ($amountMinor === 0) {
            return array_fill(0, count($lines), 0);
        }

        $allocations = [];
        $remainders = [];
        $remaining = $amountMinor;

        foreach ($lines as $index => $line) {
            [$floor, $remainder] = BigInteger::of($amountMinor)
                ->multipliedBy($line['weight'])
                ->quotientAndRemainder($totalWeight);
            $floorInt = $floor->toInt();
            $allocations[$index] = $floorInt;
            $remainders[$index] = $remainder;
            $remaining -= $floorInt;
        }

        $indices = array_keys($remainders);
        usort($indices, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a])
            ?: ($lines[$a]['sort_order'] <=> $lines[$b]['sort_order'])
            ?: ($a <=> $b));

        for ($i = 0; $i < $remaining; ++$i) {
            $allocations[$indices[$i]]++;
        }

        return array_values($allocations);
    }

    /**
     * Calculates line totals and document totals using BigDecimal + Hamilton allocation.
     *
     * @param  list<array{
     *     qty_fixed6: string,
     *     unit_minor: int,
     *     vat_rate: RationalVatRate,
     *     line_discount_minor?: int,
     *     sort_order?: int,
     * }>  $lines
     * @return array{
     *     lines: list<self>,
     *     allocated_discounts: list<int>,
     *     totals: self,
     * }
     */
    #[\NoDiscard]
    public static function calculateDocument(
        array $lines,
        int $documentDiscountMinor = 0,
        string $currency = 'RUB',
    ): array {
        if ($lines === []) {
            if ($documentDiscountMinor > 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: 'Document discount cannot be applied to an empty line set.',
                );
            }

            return [
                'lines' => [],
                'allocated_discounts' => [],
                'totals' => self::zero($currency),
            ];
        }

        $preDocBases = [];
        $weights = [];
        foreach ($lines as $idx => $line) {
            $lineDiscount = $line['line_discount_minor'] ?? 0;
            $unitMinor = $line['unit_minor'];
            if ($unitMinor < 0 || $lineDiscount < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: 'Line unit_minor and line_discount_minor must be >= 0.',
                );
            }

            try {
                $qty = ZeroFloatAssertion::parseExactDecimal($line['qty_fixed6'], 6, 'qty_fixed6');
                if (! $qty->isPositive()) {
                    throw new InvalidArgumentException('qty_fixed6 must be strictly positive.');
                }
                $base = BigDecimal::of($unitMinor)
                    ->multipliedBy($qty)
                    ->toScale(0, RoundingMode::HalfUp)
                    ->toBigInteger()
                    ->minus($lineDiscount)
                    ->toInt();
            } catch (MathException|InvalidArgumentException $e) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: $e->getMessage(),
                    previous: $e,
                );
            }

            if ($base < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: 'Line discount exceeds line subtotal.',
                );
            }

            $preDocBases[$idx] = $base;
            $weights[$idx] = [
                'weight' => $base,
                'sort_order' => $line['sort_order'] ?? ($idx + 1),
            ];
        }

        $allocated = self::allocateDiscountHamilton($documentDiscountMinor, $weights);
        $lineTotals = [];
        $sumTotals = self::zero($currency);

        foreach ($lines as $idx => $line) {
            $netBase = $preDocBases[$idx] - $allocated[$idx];
            if ($netBase < 0) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'commerce.invalid_tax_math',
                    detail: 'Allocated document discount exceeds line base.',
                );
            }
            $computed = $line['vat_rate']->computeLineTotals($netBase, $currency);
            $lineTotals[] = $computed;
            $sumTotals = $sumTotals->plus($computed);
        }

        return [
            'lines' => $lineTotals,
            'allocated_discounts' => $allocated,
            'totals' => $sumTotals,
        ];
    }

    #[\NoDiscard]
    public function plus(self $other): self
    {
        if ($this->currency !== $other->currency) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Currency mismatch: %s vs %s.', $this->currency, $other->currency),
            );
        }

        try {
            $net = BigInteger::of($this->netMinor)->plus($other->netMinor)->toInt();
            $vat = BigInteger::of($this->vatMinor)->plus($other->vatMinor)->toInt();
            $gross = BigInteger::of($this->grossMinor)->plus($other->grossMinor)->toInt();
        } catch (MathException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Monetary sum overflowed 64-bit integer minor units.',
                previous: $e,
            );
        }

        return new self($net, $vat, $gross, $this->currency);
    }
}
