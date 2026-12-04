<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Services;

use Brick\Math\BigRational;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Domain\ValueObjects\MoneyAmount;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;

/**
 * Multi-Seller `Commerz` order group splitter and promotion guard (`ADR-N22`, `ADR-N24`, `CF-22`, `S05` §5.1 Formula 6).
 *
 * Rules:
 * - `OrderGroup #1` (FlexCRM + 1st-party verticals + 1st-party sibling `iFina` / `aifina`):
 *   `RevenueShareBps = 0`, `PlatformFeeMinor = 0`, `PartnerNetMinor = 0` (0% marketplace commission).
 * - `OrderGroup #2..N` (`verified_partner`, deterministically ordered by `sellerRef` ASC):
 *   `PlatformFeeMinor = roundHalfUp(LineNetMinor * RevenueShareBps / 10000)`,
 *   `PartnerNetMinor = LineNetMinor - PlatformFeeMinor` (`PlatformFeeMinor + PartnerNetMinor === LineNetMinor`).
 * - Promotional discounts (`Commerz\Promotions`) apply ONLY to lines with `discountable = true`
 *   (proration credit/debit lines and `upon_consumption` packs are strictly untouched).
 * - Forbids combining `ru_registry_software_license` and `taxable_standard_service` in a single SKU
 *   (`DomainProblem('billing.mixed_tax_category_forbidden')`).
 *
 * @phpstan-type SplitLineSummary array{
 *     line_key: string,
 *     slot_key: string,
 *     seller_ref: string,
 *     trust_tier: string,
 *     discountable: bool,
 *     net_minor: int,
 *     vat_minor: int,
 *     gross_minor: int,
 *     revenue_share_bps: int,
 *     platform_fee_minor: int,
 *     partner_net_minor: int
 * }
 * @phpstan-type OrderGroupSummary array{
 *     group_number: int,
 *     group_kind: string,
 *     seller_ref: string,
 *     revenue_share_bps: int,
 *     total_net_minor: int,
 *     total_vat_minor: int,
 *     total_gross_minor: int,
 *     platform_fee_minor: int,
 *     partner_net_minor: int,
 *     lines: list<SplitLineSummary>
 * }
 */
final readonly class MultiSellerOrderSplitterService
{
    /** @var list<string> */
    public const array FIRST_PARTY_TRUST_TIERS = [
        'first_party_core',
        'first_party_vertical',
        'first_party_sibling',
    ];

    /** @var list<string> */
    public const array FIRST_PARTY_SELLER_REFS = [
        'flexcrm',
        'aifina',
        'ifina',
    ];

    private JcsCanonicalizer $jcs;

    public function __construct(?JcsCanonicalizer $jcs = null)
    {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * Validates a raw SKU descriptor to prevent mixing `ru_registry_software_license` and
     * `taxable_standard_service` within a single SKU (`Anti-Blocker #3`).
     *
     * @param array<string, mixed> $sku
     */
    public function assertValidSkuTaxCategory(array $sku): string
    {
        $primary = (string) ($sku['tax_category'] ?? '');
        /** @var list<string> $declared */
        $declared = is_array($sku['tax_categories'] ?? null) ? array_values($sku['tax_categories']) : [];

        return TaxRegime::assertSingleTaxCategory($primary, $declared);
    }

    /**
     * Applies a percentage promotion (`promoBps` in `0..10000`) strictly to `discountable === true` lines,
     * leaving proration lines (`discountable === false`) untouched while preserving zero-drift Net + VAT invariants.
     */
    #[\NoDiscard]
    public function applyPromotionToDiscountableLines(
        TariffQuoteBreakdown $breakdown,
        int $promoBps,
    ): TariffQuoteBreakdown {
        if ($promoBps < 0 || $promoBps > 10000) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.invalid_promotion_bps',
                detail: 'Promotion discount basis points must be between 0 and 10000.',
                context: ['promo_bps' => $promoBps],
                httpStatusOverride: 422,
            );
        }

        if ($promoBps === 0) {
            return $breakdown;
        }

        $currency = $breakdown->currency;
        /** @var array<string, BigRational> $rationalNetByKey */
        $rationalNetByKey = [];

        foreach ($breakdown->lines as $lineKey => $line) {
            TaxRegime::assertSingleTaxCategory($line->taxCategory);
            if ($line->discountable) {
                $rationalNetByKey[$lineKey] = $line->exactNetMinor
                    ->multipliedBy(10000 - $promoBps)
                    ->dividedBy(10000)
                    ->simplified();
            } else {
                $rationalNetByKey[$lineKey] = $line->exactNetMinor;
            }
        }

        $allocatedNet = MoneyAmount::allocateSignedRationals($rationalNetByKey, $currency);

        /** @var array<int, array<string, BigRational>> $vatRationalsByRate */
        $vatRationalsByRate = [];
        foreach ($breakdown->lines as $lineKey => $line) {
            $ratePercent = $line->taxRegime->vatRatePercent();
            if ($ratePercent > 0) {
                $vatRationalsByRate[$ratePercent][$lineKey] = BigRational::of($allocatedNet[$lineKey]->minor)
                    ->multipliedBy($ratePercent)
                    ->dividedBy(100)
                    ->simplified();
            }
        }

        /** @var array<string, MoneyAmount> $allocatedVatByKey */
        $allocatedVatByKey = [];
        foreach ($vatRationalsByRate as $vatInputs) {
            foreach (MoneyAmount::allocateSignedRationals($vatInputs, $currency) as $k => $vatMoney) {
                $allocatedVatByKey[$k] = $vatMoney;
            }
        }

        /** @var array<string, TariffQuoteLine> $updatedLines */
        $updatedLines = [];
        $totalNet = MoneyAmount::zero($currency);
        $totalVat = MoneyAmount::zero($currency);
        $totalGross = MoneyAmount::zero($currency);
        $prorationNet = MoneyAmount::zero($currency);

        foreach ($breakdown->lines as $lineKey => $line) {
            $net = $allocatedNet[$lineKey];
            $vat = $allocatedVatByKey[$lineKey] ?? MoneyAmount::zero($currency);
            $gross = $net->plus($vat);

            $updatedLines[$lineKey] = new TariffQuoteLine(
                lineKey: $line->lineKey,
                slotKey: $line->slotKey,
                lineKind: $line->lineKind,
                quantity: $line->quantity,
                monthlyBaseMinor: $line->monthlyBaseMinor,
                cyclePriceMinor: $line->cyclePriceMinor,
                exactNetMinor: $rationalNetByKey[$lineKey],
                net: $net,
                vat: $vat,
                gross: $gross,
                taxRegime: $line->taxRegime,
                taxCategory: $line->taxCategory,
                revenueRecognition: $line->revenueRecognition,
                discountable: $line->discountable,
                sellerRef: $line->sellerRef,
                trustTier: $line->trustTier,
                revenueShareBps: $line->revenueShareBps,
            );

            $totalNet = $totalNet->plus($net);
            $totalVat = $totalVat->plus($vat);
            $totalGross = $totalGross->plus($gross);

            if ($line->lineKind === TariffQuoteLine::KIND_PRORATION_CREDIT
                || $line->lineKind === TariffQuoteLine::KIND_PRORATION_DEBIT) {
                $prorationNet = $prorationNet->plus($net);
            }
        }

        $promoSavings = $breakdown->totalNet->minus($totalNet);
        $updatedDiscount = $breakdown->discountMinor->plus($promoSavings);

        $provisional = new TariffQuoteBreakdown(
            quoteId: $breakdown->quoteId,
            accountId: $breakdown->accountId,
            catalogVersionId: $breakdown->catalogVersionId,
            baseRevisionId: $breakdown->baseRevisionId,
            billingCycle: $breakdown->billingCycle,
            sellerTaxRegime: $breakdown->sellerTaxRegime,
            currency: $currency,
            effectiveAt: $breakdown->effectiveAt,
            prorationAnchorAt: $breakdown->prorationAnchorAt,
            prorationFactor: $breakdown->prorationFactor,
            lines: $updatedLines,
            subtotalNet: $breakdown->subtotalNet,
            discountMinor: $updatedDiscount,
            prorationNet: $prorationNet,
            totalNet: $totalNet,
            totalVat: $totalVat,
            totalGross: $totalGross,
            quoteJcsHash: str_repeat('0', 64),
            expiresAt: $breakdown->expiresAt,
            previousInvoiceVoided: $breakdown->previousInvoiceVoided,
        );

        $hash = hash('sha256', $this->jcs->canonicalizeValue($provisional->toCanonicalPayload(), zeroFloat: true));

        return new TariffQuoteBreakdown(
            quoteId: $breakdown->quoteId,
            accountId: $breakdown->accountId,
            catalogVersionId: $breakdown->catalogVersionId,
            baseRevisionId: $breakdown->baseRevisionId,
            billingCycle: $breakdown->billingCycle,
            sellerTaxRegime: $breakdown->sellerTaxRegime,
            currency: $currency,
            effectiveAt: $breakdown->effectiveAt,
            prorationAnchorAt: $breakdown->prorationAnchorAt,
            prorationFactor: $breakdown->prorationFactor,
            lines: $updatedLines,
            subtotalNet: $breakdown->subtotalNet,
            discountMinor: $updatedDiscount,
            prorationNet: $prorationNet,
            totalNet: $totalNet,
            totalVat: $totalVat,
            totalGross: $totalGross,
            quoteJcsHash: $hash,
            expiresAt: $breakdown->expiresAt,
            previousInvoiceVoided: $breakdown->previousInvoiceVoided,
        );
    }

    /**
     * Splits a `TariffQuoteBreakdown` into `OrderGroup #1` (FlexCRM + 1st-party verticals + `iFina` at 0% fee)
     * and `OrderGroup #2..N` (`verified_partner` sellers with exact `roundHalfUp` revenue share).
     *
     * @return list<OrderGroupSummary>
     */
    #[\NoDiscard]
    public function split(TariffQuoteBreakdown $breakdown, int $promoDiscountBps = 0): array
    {
        $effective = $promoDiscountBps > 0
            ? $this->applyPromotionToDiscountableLines($breakdown, $promoDiscountBps)
            : $breakdown;

        /** @var list<SplitLineSummary> $firstPartyLines */
        $firstPartyLines = [];
        /** @var array<string, list<SplitLineSummary>> $partnerLinesBySeller */
        $partnerLinesBySeller = [];
        /** @var array<string, int> $partnerBpsBySeller */
        $partnerBpsBySeller = [];

        foreach ($effective->lines as $line) {
            TaxRegime::assertSingleTaxCategory($line->taxCategory);

            if ($this->isFirstPartyLine($line)) {
                $firstPartyLines[] = [
                    'line_key' => $line->lineKey,
                    'slot_key' => $line->slotKey,
                    'seller_ref' => $line->sellerRef,
                    'trust_tier' => $line->trustTier,
                    'discountable' => $line->discountable,
                    'net_minor' => $line->net->toInt(),
                    'vat_minor' => $line->vat->toInt(),
                    'gross_minor' => $line->gross->toInt(),
                    'revenue_share_bps' => 0,
                    'platform_fee_minor' => 0,
                    'partner_net_minor' => 0,
                ];
                continue;
            }

            $bps = $line->revenueShareBps;
            $feeBig = MoneyAmount::roundHalfUp(
                BigRational::of($line->net->minor)->multipliedBy($bps)->dividedBy(10000),
            );
            $partnerNetBig = $line->net->minor->minus($feeBig);

            $sellerKey = $line->sellerRef;
            $partnerBpsBySeller[$sellerKey] = $bps;
            $partnerLinesBySeller[$sellerKey][] = [
                'line_key' => $line->lineKey,
                'slot_key' => $line->slotKey,
                'seller_ref' => $sellerKey,
                'trust_tier' => $line->trustTier,
                'discountable' => $line->discountable,
                'net_minor' => $line->net->toInt(),
                'vat_minor' => $line->vat->toInt(),
                'gross_minor' => $line->gross->toInt(),
                'revenue_share_bps' => $bps,
                'platform_fee_minor' => $feeBig->toInt(),
                'partner_net_minor' => $partnerNetBig->toInt(),
            ];
        }

        /** @var list<OrderGroupSummary> $groups */
        $groups = [];

        if ($firstPartyLines !== []) {
            $groups[] = $this->summarizeGroup(
                groupNumber: 1,
                groupKind: 'first_party',
                sellerRef: 'flexcrm',
                revenueShareBps: 0,
                lines: $firstPartyLines,
            );
        }

        ksort($partnerLinesBySeller, SORT_STRING);
        $nextGroupNumber = 2;
        foreach ($partnerLinesBySeller as $sellerRef => $partnerLines) {
            $groups[] = $this->summarizeGroup(
                groupNumber: $nextGroupNumber,
                groupKind: 'verified_partner',
                sellerRef: $sellerRef,
                revenueShareBps: $partnerBpsBySeller[$sellerRef] ?? 0,
                lines: $partnerLines,
            );
            ++$nextGroupNumber;
        }

        return $groups;
    }

    private function isFirstPartyLine(TariffQuoteLine $line): bool
    {
        if ($line->trustTier === 'verified_partner') {
            return false;
        }

        if (in_array($line->trustTier, self::FIRST_PARTY_TRUST_TIERS, true)) {
            return true;
        }

        return in_array(strtolower($line->sellerRef), self::FIRST_PARTY_SELLER_REFS, true);
    }

    /**
     * @param list<SplitLineSummary> $lines
     * @return OrderGroupSummary
     */
    private function summarizeGroup(
        int $groupNumber,
        string $groupKind,
        string $sellerRef,
        int $revenueShareBps,
        array $lines,
    ): array {
        $net = 0;
        $vat = 0;
        $gross = 0;
        $fee = 0;
        $partnerNet = 0;

        foreach ($lines as $line) {
            $net += $line['net_minor'];
            $vat += $line['vat_minor'];
            $gross += $line['gross_minor'];
            $fee += $line['platform_fee_minor'];
            $partnerNet += $line['partner_net_minor'];
        }

        return [
            'group_number' => $groupNumber,
            'group_kind' => $groupKind,
            'seller_ref' => $sellerRef,
            'revenue_share_bps' => $revenueShareBps,
            'total_net_minor' => $net,
            'total_vat_minor' => $vat,
            'total_gross_minor' => $gross,
            'platform_fee_minor' => $fee,
            'partner_net_minor' => $partnerNet,
            'lines' => $lines,
        ];
    }
}
