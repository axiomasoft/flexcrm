<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\RationalVatRate;

/**
 * Resolves RF tax rates pinned to `shipment_tax_date` (2026 VAT 22% / 22/122, USN 5% / 7%, 10%, 0/1)
 * while preserving historical locked `(vat_rate_num, vat_rate_den)` pairs on existing quotes.
 */
final readonly class TaxRateResolverService
{
    public const string VAT_2026_EFFECTIVE_DATE = '2026-01-01';

    #[\NoDiscard]
    public function resolveForDate(
        string $shipmentTaxDate,
        string $taxMode = 'standard',
        bool $included = false,
    ): RationalVatRate {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $shipmentTaxDate);
        if ($parsed === false || $parsed->format('Y-m-d') !== $shipmentTaxDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Invalid shipment_tax_date "%s"; expected YYYY-MM-DD.', $shipmentTaxDate),
            );
        }

        $normalizedMode = strtolower(trim($taxMode));

        return match ($normalizedMode) {
            'standard' => $shipmentTaxDate >= self::VAT_2026_EFFECTIVE_DATE
                ? ($included ? RationalVatRate::vat22Included() : RationalVatRate::vat22())
                : ($included ? RationalVatRate::vat20Included() : RationalVatRate::vat20()),
            'vat_22' => $included ? RationalVatRate::vat22Included() : RationalVatRate::vat22(),
            'vat_20' => $included ? RationalVatRate::vat20Included() : RationalVatRate::vat20(),
            'vat_10' => RationalVatRate::vat10($included),
            'usn_5' => RationalVatRate::usn5($included),
            'usn_7' => RationalVatRate::usn7($included),
            'no_vat', 'vat_0', 'exempt' => RationalVatRate::noVat(),
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.invalid_tax_math',
                detail: sprintf('Unsupported tax mode "%s".', $taxMode),
            ),
        };
    }

    /**
     * Preserves an already-pinned rational VAT pair `(vat_rate_num, vat_rate_den)` on historical quotes
     * so rate regime switches (e.g. 2025 -> 2026) never retroactively recalculate locked lines.
     */
    #[\NoDiscard]
    public function preserveLockedRate(int $vatRateNum, int $vatRateDen, ?bool $included = null): RationalVatRate
    {
        return RationalVatRate::fromRational($vatRateNum, $vatRateDen, included: $included);
    }

    /**
     * Builds exact `QuoteLineItem` instances and document totals via `MoneyLineTotals` (BigDecimal + Hamilton).
     *
     * @param  list<array{
     *     product_ref: string,
     *     title: string,
     *     sku?: ?string,
     *     qty_fixed6: string,
     *     unit_minor: int,
     *     line_discount_minor?: int,
     *     tax_mode?: ?string,
     *     vat_included?: ?bool,
     *     vat_rate_num?: ?int,
     *     vat_rate_den?: ?int,
     * }>  $rawLines
     * @param  array<string, QuoteLineItem>  $existingByProductRef
     * @return array{lines: list<QuoteLineItem>, totals: MoneyLineTotals}
     */
    #[\NoDiscard]
    public function calculateQuoteLines(
        string $companyId,
        string $quoteId,
        string $shipmentTaxDate,
        string $currency,
        array $rawLines,
        int $documentDiscountMinor = 0,
        string $defaultTaxMode = 'standard',
        bool $defaultVatIncluded = false,
        bool $preserveHistoricalRates = true,
        array $existingByProductRef = [],
    ): array {
        $calcInput = [];
        $resolvedRates = [];

        foreach ($rawLines as $idx => $raw) {
            $productRef = $raw['product_ref'];
            $existing = $preserveHistoricalRates ? ($existingByProductRef[$productRef] ?? null) : null;

            if (isset($raw['vat_rate_num'], $raw['vat_rate_den'])) {
                $rate = $this->preserveLockedRate(
                    (int) $raw['vat_rate_num'],
                    (int) $raw['vat_rate_den'],
                    $raw['vat_included'] ?? null,
                );
            } elseif ($existing !== null) {
                $rate = $this->preserveLockedRate(
                    $existing->vatRate->numerator,
                    $existing->vatRate->denominator,
                    $existing->vatRate->included,
                );
            } else {
                $rate = $this->resolveForDate(
                    shipmentTaxDate: $shipmentTaxDate,
                    taxMode: $raw['tax_mode'] ?? $defaultTaxMode,
                    included: $raw['vat_included'] ?? $defaultVatIncluded,
                );
            }

            $resolvedRates[$idx] = $rate;
            $calcInput[$idx] = [
                'qty_fixed6' => $raw['qty_fixed6'],
                'unit_minor' => $raw['unit_minor'],
                'vat_rate' => $rate,
                'line_discount_minor' => $raw['line_discount_minor'] ?? 0,
                'sort_order' => $idx + 1,
            ];
        }

        $doc = MoneyLineTotals::calculateDocument($calcInput, $documentDiscountMinor, $currency);

        $items = [];
        foreach ($rawLines as $idx => $raw) {
            $items[] = new QuoteLineItem(
                id: UuidV7::generate(),
                companyId: $companyId,
                quoteId: $quoteId,
                lineNo: $idx + 1,
                productRef: $raw['product_ref'],
                title: $raw['title'],
                sku: $raw['sku'] ?? null,
                qtyFixed6: $raw['qty_fixed6'],
                unitMinor: $raw['unit_minor'],
                vatRate: $resolvedRates[$idx],
                totals: $doc['lines'][$idx],
                lineDiscountMinor: ($raw['line_discount_minor'] ?? 0) + $doc['allocated_discounts'][$idx],
            );
        }

        return [
            'lines' => $items,
            'totals' => $doc['totals'],
        ];
    }
}
