<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Entities;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\RationalVatRate;
use InvalidArgumentException;

/**
 * Quote line item (`commerce.quote_line_items`) pinning `(vat_rate_num, vat_rate_den)` and exact totals.
 */
final readonly class QuoteLineItem
{
    public string $title;

    public string $qtyFixed6;

    public function __construct(
        public string $id,
        public string $companyId,
        public string $quoteId,
        public int $lineNo,
        public string $productRef,
        string $title,
        public ?string $sku,
        string $qtyFixed6,
        public int $unitMinor,
        public RationalVatRate $vatRate,
        public MoneyLineTotals $totals,
        public int $lineDiscountMinor = 0,
    ) {
        if ($lineNo < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Quote line_no must be >= 1.',
            );
        }

        $trimmedTitle = trim($title);
        if ($trimmedTitle === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid',
                detail: 'Quote line title must not be empty.',
            );
        }

        if ($unitMinor < 0 || $lineDiscountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Quote line unitMinor and lineDiscountMinor must be >= 0.',
            );
        }

        try {
            $parsedQty = ZeroFloatAssertion::parseExactDecimal($qtyFixed6, 6, 'qty_fixed6');
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: $e->getMessage(),
                previous: $e,
            );
        }

        if (! $parsedQty->isPositive()) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: 'Quote line qty_fixed6 must be strictly positive.',
            );
        }

        $this->title = $trimmedTitle;
        $this->qtyFixed6 = (string) $parsedQty->toScale(6);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSnapshotArray(): array
    {
        return [
            'id' => $this->id,
            'line_no' => $this->lineNo,
            'product_ref' => $this->productRef,
            'title' => $this->title,
            'sku' => $this->sku,
            'qty_fixed6' => $this->qtyFixed6,
            'unit_minor' => $this->unitMinor,
            'line_discount_minor' => $this->lineDiscountMinor,
            'vat_rate_num' => $this->vatRate->numerator,
            'vat_rate_den' => $this->vatRate->denominator,
            'tax_code' => $this->vatRate->taxCode,
            'net_minor' => $this->totals->netMinor,
            'vat_minor' => $this->totals->vatMinor,
            'gross_minor' => $this->totals->grossMinor,
            'currency' => $this->totals->currency,
        ];
    }
}
