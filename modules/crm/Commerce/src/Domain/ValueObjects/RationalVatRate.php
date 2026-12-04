<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\ValueObjects;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Immutable rational VAT rate `(vat_rate_num, vat_rate_den)` pinned to `shipment_tax_date`.
 * Supports RF 2026 rates (22/100, 22/122 included, USN 5%/7%, 10%, 0/1) and historical locked rates
 * with strictly zero float arithmetic via `Brick\Math\BigDecimal`.
 */
final readonly class RationalVatRate
{
    public string $taxCode;

    public function __construct(
        public int $numerator,
        public int $denominator,
        string $taxCode = 'custom',
        public bool $included = false,
    ) {
        if ($denominator <= 0 || $numerator < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf(
                    'Invalid rational VAT rate %d/%d: denominator must be > 0 and numerator >= 0.',
                    $numerator,
                    $denominator,
                ),
            );
        }

        if ($included && $numerator > 0 && $denominator <= $numerator) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf(
                    'Included VAT rate %d/%d must have denominator strictly greater than numerator.',
                    $numerator,
                    $denominator,
                ),
            );
        }

        $trimmedCode = trim($taxCode);
        if ($trimmedCode === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'VAT taxCode must not be empty.',
            );
        }

        $this->taxCode = $trimmedCode;
    }

    public static function vat22(): self
    {
        return new self(22, 100, 'vat_22', false);
    }

    public static function vat22Included(): self
    {
        return new self(22, 122, 'vat_22_included', true);
    }

    public static function vat20(): self
    {
        return new self(20, 100, 'vat_20', false);
    }

    public static function vat20Included(): self
    {
        return new self(20, 120, 'vat_20_included', true);
    }

    public static function vat10(bool $included = false): self
    {
        return $included
            ? new self(10, 110, 'vat_10_included', true)
            : new self(10, 100, 'vat_10', false);
    }

    public static function usn5(bool $included = false): self
    {
        return $included
            ? new self(5, 105, 'usn_5_included', true)
            : new self(5, 100, 'usn_5', false);
    }

    public static function usn7(bool $included = false): self
    {
        return $included
            ? new self(7, 107, 'usn_7_included', true)
            : new self(7, 100, 'usn_7', false);
    }

    public static function noVat(): self
    {
        return new self(0, 1, 'no_vat', false);
    }

    public static function fromRational(
        int $numerator,
        int $denominator,
        ?string $taxCode = null,
        ?bool $included = null,
    ): self {
        $inferredIncluded = $included ?? ($numerator > 0 && $denominator === 100 + $numerator);
        $inferredCode = $taxCode ?? match ([$numerator, $denominator, $inferredIncluded]) {
            [22, 100, false] => 'vat_22',
            [22, 122, true] => 'vat_22_included',
            [20, 100, false] => 'vat_20',
            [20, 120, true] => 'vat_20_included',
            [10, 100, false] => 'vat_10',
            [10, 110, true] => 'vat_10_included',
            [7, 100, false] => 'usn_7',
            [7, 107, true] => 'usn_7_included',
            [5, 100, false] => 'usn_5',
            [5, 105, true] => 'usn_5_included',
            [0, 1, false], [0, 100, false] => 'no_vat',
            default => sprintf('vat_%d_%d', $numerator, $denominator),
        };

        return new self($numerator, $denominator, $inferredCode, $inferredIncluded);
    }

    #[\NoDiscard]
    public function computeVatMinor(int $baseMinor): int
    {
        if ($baseMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Taxable base minor units must be >= 0.',
            );
        }

        if ($this->numerator === 0 || $baseMinor === 0) {
            return 0;
        }

        try {
            return BigDecimal::of($baseMinor)
                ->multipliedBy($this->numerator)
                ->dividedBy($this->denominator, 0, RoundingMode::HalfUp)
                ->toBigInteger()
                ->toInt();
        } catch (MathException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'VAT calculation failed or overflowed 64-bit integer minor units.',
                previous: $e,
            );
        }
    }

    #[\NoDiscard]
    public function computeLineTotals(int $baseMinor, string $currency = 'RUB'): MoneyLineTotals
    {
        $vatMinor = $this->computeVatMinor($baseMinor);

        if ($this->included) {
            $grossMinor = $baseMinor;
            $netMinor = $grossMinor - $vatMinor;

            return new MoneyLineTotals($netMinor, $vatMinor, $grossMinor, $currency);
        }

        $netMinor = $baseMinor;
        $grossMinor = $netMinor + $vatMinor;

        return new MoneyLineTotals($netMinor, $vatMinor, $grossMinor, $currency);
    }

    public function asFractionString(): string
    {
        return sprintf('%d/%d', $this->numerator, $this->denominator);
    }
}
