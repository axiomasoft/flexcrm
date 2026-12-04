<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Services;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\TariffPriceCalculator;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Modules\Billing\Domain\Contracts\PricingQuoteRepository;
use FlexCrm\Modules\Billing\Domain\ValueObjects\MoneyAmount;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use InvalidArgumentException;

/**
 * Authoritative Modular Tariff v2 price calculator (`ADR-N22`, `S02`, `S05` §5.1).
 *
 * Implements all 6 exact rational formulas on `Brick\Math\BigRational` -> `Brick\Math\BigInteger` (`0` `float`):
 * 1. Monthly component base `M_i(q_i)` across `graduated`, `flat_unit`, `volume`, and `none`.
 * 2. Cycle & bundle discounts (`m in {1, 3, 12}`, `d_bundle in {0, 500, 1000}` bps strictly on `^app:`,
 *    `d_cycle in {0, 500, 1500}` bps; `upon_consumption` bypasses `m` and discounts).
 * 3. Co-terming & per-second UTC proration `f_rem` (28/29/30/31-day months & 366-day leap years `31 622 400 s`,
 *    `0` credit when previous invoice is `unpaid`/`pending`, no proration on `upon_consumption`,
 *    `discountable = false` on all proration lines).
 * 4. Commercial `roundHalfUp` and signed Hamilton largest-remainder allocation (`floor -> -infinity`,
 *    3-level tie-break `rem_i DESC, |x_i| DESC, lineKey ASC`).
 * 5. Russian VAT 22% (425-ФЗ) / `vat_exempt_149_2_26` / `usn_vat_5` / `usn_vat_7` with zero kopek drift.
 * 6. 15-minute `entitlements.cp_pricing_quotes` lock (`quote_jcs_hash` RFC 8785 JCS SHA-256) and atomic
 *    `consumeLockedQuote()` (`409 billing.pricing_quote_expired_or_stale`).
 */
final readonly class HamiltonTariffPriceCalculator implements TariffPriceCalculator
{
    public const int QUOTE_LOCK_TTL_SECONDS = 900;

    private JcsCanonicalizer $jcs;

    /**
     * @param ?Closure(): DateTimeImmutable $clock Optional deterministic UTC clock
     */
    public function __construct(
        private ?PricingQuoteRepository $quotes = null,
        private ?InvoiceRepository $invoices = null,
        ?JcsCanonicalizer $jcs = null,
        private ?Closure $clock = null,
    ) {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    #[\NoDiscard]
    public function calculate(object|array $request): TariffQuoteBreakdown
    {
        $quoteRequest = match (true) {
            $request instanceof TariffQuoteRequest => $request,
            is_array($request) => TariffQuoteRequest::fromArray($request),
            default => throw new InvalidArgumentException(sprintf(
                'Expected %s or array, got %s.',
                TariffQuoteRequest::class,
                $request::class,
            )),
        };

        $currency = $quoteRequest->currency;
        $isMidCycle = $quoteRequest->isMidCycleProration();
        $fRem = $this->computeProrationFactor($quoteRequest);

        $bundleDiscountBySlot = $this->resolveBundleDiscountsBySlot($quoteRequest);
        $cycleMultiplier = $quoteRequest->billingCycle->monthsMultiplier();
        $cycleDiscountBps = $quoteRequest->cycleDiscountBpsOverride ?? $quoteRequest->billingCycle->defaultDiscountBps();

        /**
         * @var array<string, array{
         *     slot_key: string,
         *     line_kind: string,
         *     quantity: int,
         *     monthly_base: BigInteger,
         *     undiscounted_cycle: BigRational,
         *     cycle_price: BigRational,
         *     exact_net: BigRational,
         *     tax_regime: TaxRegime,
         *     tax_category: string,
         *     revenue_recognition: string,
         *     discountable: bool,
         *     seller_ref: string,
         *     trust_tier: string,
         *     revenue_share_bps: int
         * }> $draftLines
         */
        $draftLines = [];
        /** @var array<string, BigRational> $rationalNetByKey */
        $rationalNetByKey = [];

        $previousInvoiceVoided = false;
        if ($isMidCycle && $quoteRequest->isPreviousInvoiceUnpaid()) {
            $previousInvoiceVoided = true;
            if ($this->invoices !== null && $quoteRequest->previousInvoiceId !== null) {
                $this->invoices->voidUnpaidInvoice(
                    $quoteRequest->accountId,
                    $quoteRequest->previousInvoiceId,
                    $this->nowUtc(),
                );
            }
        }

        // Formula 3A — Previous billed credit lines on mid-cycle change
        if ($isMidCycle && $fRem !== null) {
            foreach ($quoteRequest->previousBilledItems as $prev) {
                $slotKey = trim((string) $prev['slot_key']);
                if ($slotKey === '') {
                    throw new InvalidArgumentException('previousBilledItems entry requires non-empty slot_key.');
                }

                $declaredCategories = isset($prev['tax_categories']) && is_array($prev['tax_categories'])
                    ? array_values($prev['tax_categories'])
                    : [];
                $rawCategory = (string) ($prev['tax_category'] ?? TaxRegime::CATEGORY_SOFTWARE_LICENSE);
                $taxCategory = TaxRegime::assertSingleTaxCategory($rawCategory, $declaredCategories);

                $explicitRegime = $this->parseOptionalTaxRegime($prev['tax_regime'] ?? null);
                $lineTaxRegime = TaxRegime::resolveForComponent(
                    sellerRegime: $quoteRequest->sellerTaxRegime,
                    taxCategory: $taxCategory,
                    softwareRegistryExempt: $quoteRequest->softwareRegistryExempt,
                    explicitLineRegime: $explicitRegime,
                    declaredCategories: $declaredCategories,
                );

                $billedMinor = BigInteger::of($prev['billed_cycle_minor']);
                if ($billedMinor->isNegative()) {
                    throw new InvalidArgumentException(sprintf('billed_cycle_minor for "%s" must be non-negative.', $slotKey));
                }

                $exactCredit = $previousInvoiceVoided
                    ? BigRational::zero()
                    : BigRational::of($billedMinor->negated())->multipliedBy($fRem)->simplified();

                $lineKey = 'credit:'.$slotKey;
                $draftLines[$lineKey] = [
                    'slot_key' => $slotKey,
                    'line_kind' => TariffQuoteLine::KIND_PRORATION_CREDIT,
                    'quantity' => 0,
                    'monthly_base' => BigInteger::zero(),
                    'undiscounted_cycle' => BigRational::zero(),
                    'cycle_price' => BigRational::of($billedMinor->negated()),
                    'exact_net' => $exactCredit,
                    'tax_regime' => $lineTaxRegime,
                    'tax_category' => $taxCategory,
                    'revenue_recognition' => TariffQuoteLine::RECOGNITION_RATABLE,
                    'discountable' => false,
                    'seller_ref' => (string) ($prev['seller_ref'] ?? 'flexcrm'),
                    'trust_tier' => (string) ($prev['trust_tier'] ?? 'first_party_core'),
                    'revenue_share_bps' => (int) ($prev['revenue_share_bps'] ?? 0),
                ];
                $rationalNetByKey[$lineKey] = $exactCredit;
            }
        }

        // Formula 1 + Formula 2 + Formula 3B — Target items
        foreach ($quoteRequest->items as $item) {
            $slotKey = trim((string) $item['slot_key']);
            if ($slotKey === '') {
                throw new InvalidArgumentException('Quote item requires non-empty slot_key.');
            }

            $declaredCategories = isset($item['tax_categories']) && is_array($item['tax_categories'])
                ? array_values($item['tax_categories'])
                : [];
            $rawCategory = (string) ($item['tax_category'] ?? TaxRegime::CATEGORY_SOFTWARE_LICENSE);
            $taxCategory = TaxRegime::assertSingleTaxCategory($rawCategory, $declaredCategories);

            $explicitRegime = $this->parseOptionalTaxRegime($item['tax_regime'] ?? null);
            $lineTaxRegime = TaxRegime::resolveForComponent(
                sellerRegime: $quoteRequest->sellerTaxRegime,
                taxCategory: $taxCategory,
                softwareRegistryExempt: $quoteRequest->softwareRegistryExempt,
                explicitLineRegime: $explicitRegime,
                declaredCategories: $declaredCategories,
            );

            $quantity = (int) $item['quantity'];
            $flatFeeMinor = (int) ($item['flat_fee_minor'] ?? 0);
            if ($quantity === 0 && $flatFeeMinor === 0) {
                continue;
            }

            $monthlyBase = $this->computeMonthlyComponentBase($item);
            $recognition = (string) ($item['revenue_recognition'] ?? TariffQuoteLine::RECOGNITION_RATABLE);
            if (!in_array($recognition, [
                TariffQuoteLine::RECOGNITION_RATABLE,
                TariffQuoteLine::RECOGNITION_UPON_CONSUMPTION,
            ], true)) {
                throw new InvalidArgumentException(sprintf('Unsupported revenue_recognition "%s" on "%s".', $recognition, $slotKey));
            }

            if ($recognition === TariffQuoteLine::RECOGNITION_UPON_CONSUMPTION) {
                // Formula 2 & 3: upon_consumption bypasses cycle multiplier, bundle/cycle discounts, and proration
                $undiscountedCycle = BigRational::of($monthlyBase);
                $cyclePrice = BigRational::of($monthlyBase);
                $exactNet = $cyclePrice;
                $lineKey = $slotKey;
                $lineKind = TariffQuoteLine::KIND_USAGE_PACK;
                $discountable = $isMidCycle ? false : (bool) ($item['discountable'] ?? false);
            } else {
                $bundleBps = ($item['bundle_discount_eligible'] ?? true) === false
                    ? 0
                    : ($bundleDiscountBySlot[$slotKey] ?? 0);

                $undiscountedCycle = BigRational::of($monthlyBase)->multipliedBy($cycleMultiplier);
                $cyclePrice = $undiscountedCycle
                    ->multipliedBy(10000 - $bundleBps)
                    ->dividedBy(10000)
                    ->multipliedBy(10000 - $cycleDiscountBps)
                    ->dividedBy(10000)
                    ->simplified();

                if ($isMidCycle && $fRem !== null) {
                    $exactNet = $cyclePrice->multipliedBy($fRem)->simplified();
                    $lineKey = 'debit:'.$slotKey;
                    $lineKind = TariffQuoteLine::KIND_PRORATION_DEBIT;
                    $discountable = false;
                } else {
                    $exactNet = $cyclePrice;
                    $lineKey = 'cycle:'.$slotKey;
                    $lineKind = TariffQuoteLine::KIND_CYCLE;
                    $discountable = (bool) ($item['discountable'] ?? true);
                }
            }

            $draftLines[$lineKey] = [
                'slot_key' => $slotKey,
                'line_kind' => $lineKind,
                'quantity' => $quantity,
                'monthly_base' => $monthlyBase,
                'undiscounted_cycle' => $undiscountedCycle,
                'cycle_price' => $cyclePrice,
                'exact_net' => $exactNet,
                'tax_regime' => $lineTaxRegime,
                'tax_category' => $taxCategory,
                'revenue_recognition' => $recognition,
                'discountable' => $discountable,
                'seller_ref' => (string) ($item['seller_ref'] ?? 'flexcrm'),
                'trust_tier' => (string) ($item['trust_tier'] ?? 'first_party_core'),
                'revenue_share_bps' => (int) ($item['revenue_share_bps'] ?? 0),
            ];
            $rationalNetByKey[$lineKey] = $exactNet;
        }

        // Formula 4 — Signed Hamilton allocation for Net amounts
        $allocatedNet = MoneyAmount::allocateSignedRationals($rationalNetByKey, $currency);

        // Formula 5 — Per-rate signed Hamilton allocation for VAT amounts (zero drift)
        /** @var array<int, array<string, BigRational>> $vatRationalsByRate */
        $vatRationalsByRate = [];
        foreach ($draftLines as $lineKey => $draft) {
            $ratePercent = $draft['tax_regime']->vatRatePercent();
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

        /** @var array<string, TariffQuoteLine> $finalLines */
        $finalLines = [];
        $totalNet = MoneyAmount::zero($currency);
        $totalVat = MoneyAmount::zero($currency);
        $totalGross = MoneyAmount::zero($currency);
        $subtotalUndiscounted = BigRational::zero();
        $discountedCycleTotal = BigRational::zero();
        $prorationNet = MoneyAmount::zero($currency);

        ksort($draftLines, SORT_STRING);
        foreach ($draftLines as $lineKey => $draft) {
            $netMoney = $allocatedNet[$lineKey] ?? MoneyAmount::zero($currency);
            $vatMoney = $allocatedVatByKey[$lineKey] ?? MoneyAmount::zero($currency);
            $grossMoney = $netMoney->plus($vatMoney);

            $finalLines[$lineKey] = new TariffQuoteLine(
                lineKey: $lineKey,
                slotKey: $draft['slot_key'],
                lineKind: $draft['line_kind'],
                quantity: $draft['quantity'],
                monthlyBaseMinor: $draft['monthly_base'],
                cyclePriceMinor: $draft['cycle_price'],
                exactNetMinor: $draft['exact_net'],
                net: $netMoney,
                vat: $vatMoney,
                gross: $grossMoney,
                taxRegime: $draft['tax_regime'],
                taxCategory: $draft['tax_category'],
                revenueRecognition: $draft['revenue_recognition'],
                discountable: $draft['discountable'],
                sellerRef: $draft['seller_ref'],
                trustTier: $draft['trust_tier'],
                revenueShareBps: $draft['revenue_share_bps'],
            );

            $totalNet = $totalNet->plus($netMoney);
            $totalVat = $totalVat->plus($vatMoney);
            $totalGross = $totalGross->plus($grossMoney);

            if ($draft['line_kind'] === TariffQuoteLine::KIND_CYCLE || $draft['line_kind'] === TariffQuoteLine::KIND_USAGE_PACK) {
                $subtotalUndiscounted = $subtotalUndiscounted->plus($draft['undiscounted_cycle']);
                $discountedCycleTotal = $discountedCycleTotal->plus($draft['cycle_price']);
            } else {
                $prorationNet = $prorationNet->plus($netMoney);
            }
        }

        $subtotalMoney = $isMidCycle
            ? $totalNet
            : new MoneyAmount(MoneyAmount::roundHalfUp($subtotalUndiscounted), $currency);
        $discountMoney = $isMidCycle
            ? MoneyAmount::zero($currency)
            : new MoneyAmount(MoneyAmount::roundHalfUp($subtotalUndiscounted->minus($discountedCycleTotal)), $currency);

        $provisional = new TariffQuoteBreakdown(
            quoteId: null,
            accountId: $quoteRequest->accountId,
            catalogVersionId: $quoteRequest->catalogVersionId,
            baseRevisionId: $quoteRequest->baseRevisionId,
            billingCycle: $quoteRequest->billingCycle,
            sellerTaxRegime: $quoteRequest->sellerTaxRegime,
            currency: $currency,
            effectiveAt: $quoteRequest->effectiveAt,
            prorationAnchorAt: $quoteRequest->periodEndAt,
            prorationFactor: $fRem,
            lines: $finalLines,
            subtotalNet: $subtotalMoney,
            discountMinor: $discountMoney,
            prorationNet: $prorationNet,
            totalNet: $totalNet,
            totalVat: $totalVat,
            totalGross: $totalGross,
            quoteJcsHash: str_repeat('0', 64),
            expiresAt: null,
            previousInvoiceVoided: $previousInvoiceVoided,
        );

        $canonicalPayload = [
            'breakdown' => $provisional->toCanonicalPayload(),
            'request' => $quoteRequest->toCanonicalArray(),
        ];
        $jcsCanonical = $this->jcs->canonicalizeValue($canonicalPayload, zeroFloat: true);
        $quoteJcsHash = hash('sha256', $jcsCanonical);

        $quoteId = null;
        $expiresAt = null;

        // Formula 6 — Optional 15-minute lock in `entitlements.cp_pricing_quotes`
        if ($quoteRequest->lockQuote) {
            if ($this->quotes === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'billing.quote_repository_unavailable',
                    detail: 'PricingQuoteRepository is required when lockQuote = true.',
                    httpStatusOverride: 503,
                );
            }

            $quoteId = UuidV7::generate();
            $lockedAt = $this->nowUtc();
            $expiresAt = $lockedAt->modify(sprintf('+%d seconds', self::QUOTE_LOCK_TTL_SECONDS));

            $this->quotes->lockQuote([
                'id' => $quoteId,
                'account_id' => $quoteRequest->accountId,
                'catalog_version_id' => preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $quoteRequest->catalogVersionId) === 1
                    ? $quoteRequest->catalogVersionId
                    : null,
                'base_revision_id' => $quoteRequest->baseRevisionId,
                'quote_jcs_hash' => $quoteJcsHash,
                'currency' => $currency,
                'billing_cycle' => $quoteRequest->billingCycle->value,
                'tax_regime' => $quoteRequest->sellerTaxRegime->value,
                'status' => 'locked',
                'proration_anchor_at' => $quoteRequest->periodEndAt?->format('Y-m-d\TH:i:s\Z'),
                'effective_at' => $quoteRequest->effectiveAt->format('Y-m-d\TH:i:s\Z'),
                'subtotal_net_minor' => $subtotalMoney->toInt(),
                'discount_minor' => $discountMoney->toInt(),
                'proration_net_minor' => $prorationNet->toInt(),
                'total_net_minor' => $totalNet->toInt(),
                'vat_minor' => $totalVat->toInt(),
                'total_vat_minor' => $totalVat->toInt(),
                'total_gross_minor' => $totalGross->toInt(),
                'total_payable_minor' => $totalGross->toInt(),
                'payload' => $canonicalPayload,
                'request_payload' => $quoteRequest->toCanonicalArray(),
                'breakdown_payload' => $provisional->toCanonicalPayload(),
                'expires_at' => $expiresAt->format('Y-m-d\TH:i:s\Z'),
                'consumed_at' => null,
                'consumed_invoice_id' => null,
            ]);
        }

        return new TariffQuoteBreakdown(
            quoteId: $quoteId,
            accountId: $quoteRequest->accountId,
            catalogVersionId: $quoteRequest->catalogVersionId,
            baseRevisionId: $quoteRequest->baseRevisionId,
            billingCycle: $quoteRequest->billingCycle,
            sellerTaxRegime: $quoteRequest->sellerTaxRegime,
            currency: $currency,
            effectiveAt: $quoteRequest->effectiveAt,
            prorationAnchorAt: $quoteRequest->periodEndAt,
            prorationFactor: $fRem,
            lines: $finalLines,
            subtotalNet: $subtotalMoney,
            discountMinor: $discountMoney,
            prorationNet: $prorationNet,
            totalNet: $totalNet,
            totalVat: $totalVat,
            totalGross: $totalGross,
            quoteJcsHash: $quoteJcsHash,
            expiresAt: $expiresAt,
            previousInvoiceVoided: $previousInvoiceVoided,
        );
    }

    #[\NoDiscard]
    public function consumeLockedQuote(
        string $accountId,
        string $quoteId,
        string $expectedJcsHash,
        ?string $currentBaseRevisionId,
        ?string $consumedInvoiceId = null,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($this->quotes === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'billing.quote_repository_unavailable',
                detail: 'PricingQuoteRepository is required to consume a locked quote.',
                httpStatusOverride: 503,
            );
        }

        $effectiveNow = ($now ?? $this->nowUtc())->setTimezone(new DateTimeZone('UTC'));
        $consumed = $this->quotes->consumeAtomically(
            accountId: $accountId,
            quoteId: $quoteId,
            expectedJcsHash: $expectedJcsHash,
            currentBaseRevisionId: $currentBaseRevisionId,
            now: $effectiveNow,
            consumedInvoiceId: $consumedInvoiceId,
        );

        if ($consumed === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.pricing_quote_expired_or_stale',
                detail: 'Locked pricing quote is expired, already consumed, hash-mismatched, or superseded by a newer revision.',
                context: [
                    'account_id' => $accountId,
                    'quote_id' => $quoteId,
                ],
                httpStatusOverride: 409,
            );
        }

        return $consumed;
    }

    /**
     * Formula 1 — Monthly component base `M_i(q_i)` in exact integer minor units (`BigInteger`).
     *
     * @param array<string, mixed> $item
     */
    public function computeMonthlyComponentBase(array $item): BigInteger
    {
        $slotKey = (string) ($item['slot_key'] ?? '');
        $qty = (int) ($item['quantity'] ?? 0);
        $minQty = (int) ($item['min_qty'] ?? 0);
        $maxQty = isset($item['max_qty']) ? (int) $item['max_qty'] : null;
        $unitStep = (int) ($item['unit_step'] ?? 1);
        $flatFee = BigInteger::of((int) ($item['flat_fee_minor'] ?? 0));
        $tierMode = (string) ($item['tier_mode'] ?? 'flat_unit');

        if ($flatFee->isNegative()) {
            throw new InvalidArgumentException(sprintf('flat_fee_minor cannot be negative on "%s".', $slotKey));
        }
        if ($unitStep < 1) {
            throw new InvalidArgumentException(sprintf('unit_step must be >= 1 on "%s".', $slotKey));
        }
        if ($qty < $minQty || ($maxQty !== null && $qty > $maxQty) || ($qty > 0 && ($qty % $unitStep) !== 0)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.invalid_component_quantity',
                detail: sprintf('Quantity %d is outside allowed bounds or unit_step for "%s".', $qty, $slotKey),
                context: ['slot_key' => $slotKey, 'quantity' => $qty],
                httpStatusOverride: 422,
            );
        }

        if ($tierMode === 'none') {
            return $flatFee;
        }

        /** @var list<array{min_qty: int, max_qty: ?int, unit_price_minor: int}> $bands */
        $bands = is_array($item['price_bands'] ?? null) ? array_values($item['price_bands']) : [];
        if ($qty === 0) {
            return $flatFee;
        }
        if ($bands === []) {
            throw new InvalidArgumentException(sprintf('price_bands required for tier_mode "%s" on "%s".', $tierMode, $slotKey));
        }

        usort($bands, static fn (array $a, array $b): int => ((int) $a['min_qty']) <=> ((int) $b['min_qty']));

        if ($tierMode === 'flat_unit') {
            $unitPrice = BigInteger::of((int) $bands[0]['unit_price_minor']);

            return $flatFee->plus($unitPrice->multipliedBy($qty));
        }

        if ($tierMode === 'volume') {
            foreach ($bands as $band) {
                $a = (int) $band['min_qty'];
                $b = isset($band['max_qty']) ? (int) $band['max_qty'] : null;
                if ($qty >= $a && ($b === null || $qty <= $b)) {
                    $unitPrice = BigInteger::of((int) $band['unit_price_minor']);

                    return $flatFee->plus($unitPrice->multipliedBy($qty));
                }
            }

            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.missing_volume_band',
                detail: sprintf('No volume price band covers quantity %d on "%s".', $qty, $slotKey),
                context: ['slot_key' => $slotKey, 'quantity' => $qty],
                httpStatusOverride: 422,
            );
        }

        if ($tierMode === 'graduated') {
            $variableTotal = BigInteger::zero();
            foreach ($bands as $band) {
                $a = (int) $band['min_qty'];
                if ($a > $qty) {
                    continue;
                }
                $b = isset($band['max_qty']) ? (int) $band['max_qty'] : $qty;
                $upper = min($qty, $b);
                if ($upper < $a) {
                    continue;
                }
                $unitsInBand = ($upper - $a) + 1;
                $unitPrice = BigInteger::of((int) $band['unit_price_minor']);
                $variableTotal = $variableTotal->plus($unitPrice->multipliedBy($unitsInBand));
            }

            return $flatFee->plus($variableTotal);
        }

        throw new InvalidArgumentException(sprintf('Unsupported tier_mode "%s" on "%s".', $tierMode, $slotKey));
    }

    private function computeProrationFactor(TariffQuoteRequest $request): ?BigRational
    {
        if (!$request->isMidCycleProration() || $request->periodStartAt === null || $request->periodEndAt === null) {
            return null;
        }

        $startSec = (int) $request->periodStartAt->format('U');
        $endSec = (int) $request->periodEndAt->format('U');
        $effSec = (int) $request->effectiveAt->format('U');

        $totalSeconds = $endSec - $startSec;
        $remainingSeconds = $endSec - $effSec;

        return BigRational::ofFraction($remainingSeconds, $totalSeconds)->simplified();
    }

    /**
     * Resolves bundle discount bps per slot (`500` bps for >= 2 distinct `^app:`, `1000` bps for >= 3 distinct `^app:`).
     *
     * @return array<string, int>
     */
    private function resolveBundleDiscountsBySlot(TariffQuoteRequest $request): array
    {
        $rules = $request->resolvedBundleRules();
        if ($rules === []) {
            return [];
        }

        $activeSlots = [];
        foreach ($request->items as $item) {
            $slotKey = trim((string) ($item['slot_key'] ?? ''));
            $qty = (int) ($item['quantity'] ?? 0);
            $flat = (int) ($item['flat_fee_minor'] ?? 0);
            $recognition = (string) ($item['revenue_recognition'] ?? TariffQuoteLine::RECOGNITION_RATABLE);
            if ($slotKey !== '' && ($qty > 0 || $flat > 0) && $recognition === TariffQuoteLine::RECOGNITION_RATABLE) {
                $activeSlots[$slotKey] = true;
            }
        }

        $slotNames = array_keys($activeSlots);
        /** @var array<string, int> $discountsBySlot */
        $discountsBySlot = [];

        foreach ($rules as $rule) {
            $rawPattern = (string) ($rule['eligible_slot_pattern'] ?? '^app:');
            $regex = str_starts_with($rawPattern, '/') ? $rawPattern : '/'.$rawPattern.'/';
            $minDistinct = (int) $rule['min_distinct_apps'];
            $bps = (int) $rule['discount_bps'];

            $matched = [];
            foreach ($slotNames as $slot) {
                if (preg_match($regex, $slot) === 1) {
                    $matched[] = $slot;
                }
            }

            if (count($matched) >= $minDistinct) {
                foreach ($matched as $slot) {
                    $current = $discountsBySlot[$slot] ?? 0;
                    if ($bps > $current) {
                        $discountsBySlot[$slot] = $bps;
                    }
                }
            }
        }

        return $discountsBySlot;
    }

    private function parseOptionalTaxRegime(mixed $raw): ?TaxRegime
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if ($raw instanceof TaxRegime) {
            return $raw;
        }

        return TaxRegime::from((string) $raw);
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
