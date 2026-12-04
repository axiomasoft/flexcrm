<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Immutable input specification for `TariffPriceCalculator` (`ADR-N22`, `S05` §5.1).
 *
 * Supports:
 * - Full-cycle calculations (`monthly`, `quarterly`, `annual`) across all 4 tier modes (`graduated`, `flat_unit`, `volume`, `none`)
 * - Mid-cycle co-terming & per-second UTC proration (`[periodStartAt, periodEndAt)` with `effectiveAt`)
 * - Paid-debit rule (`settled` / `net_terms_accepted` vs `unpaid` / `pending` voiding with `0` credit)
 * - `upon_consumption` non-prorated packs (`pack:ai_credits_1m`)
 * - Mixed or single-seller `OrderGroup` metadata and 15-minute `lockQuote` persistence
 *
 * @phpstan-type PriceBandSpec array{
 *     min_qty: int,
 *     max_qty: ?int,
 *     unit_price_minor: int
 * }
 * @phpstan-type QuoteComponentItem array{
 *     slot_key: string,
 *     quantity: int,
 *     tier_mode?: string,
 *     flat_fee_minor?: int,
 *     min_qty?: int,
 *     max_qty?: ?int,
 *     unit_step?: int,
 *     price_bands?: list<PriceBandSpec>,
 *     tax_category?: string,
 *     tax_categories?: list<string>,
 *     tax_regime?: TaxRegime|string|null,
 *     revenue_recognition?: string,
 *     bundle_discount_eligible?: bool,
 *     discountable?: bool,
 *     seller_ref?: string,
 *     trust_tier?: string,
 *     revenue_share_bps?: int
 * }
 * @phpstan-type PreviousBilledItem array{
 *     slot_key: string,
 *     billed_cycle_minor: int,
 *     tax_category?: string,
 *     tax_categories?: list<string>,
 *     tax_regime?: TaxRegime|string|null,
 *     seller_ref?: string,
 *     trust_tier?: string,
 *     revenue_share_bps?: int
 * }
 * @phpstan-type BundleDiscountRule array{
 *     min_distinct_apps: int,
 *     eligible_slot_pattern?: string,
 *     discount_bps: int
 * }
 */
final readonly class TariffQuoteRequest
{
    public const string INVOICE_STATUS_SETTLED = 'settled';
    public const string INVOICE_STATUS_NET_TERMS = 'net_terms_accepted';
    public const string INVOICE_STATUS_UNPAID = 'unpaid';
    public const string INVOICE_STATUS_PENDING = 'pending';
    public const string INVOICE_STATUS_NONE = 'none';

    /** @var list<BundleDiscountRule> */
    public const array DEFAULT_BUNDLE_RULES = [
        ['min_distinct_apps' => 2, 'eligible_slot_pattern' => '/^app:/', 'discount_bps' => 500],
        ['min_distinct_apps' => 3, 'eligible_slot_pattern' => '/^app:/', 'discount_bps' => 1000],
    ];

    public DateTimeImmutable $effectiveAt;
    public ?DateTimeImmutable $periodStartAt;
    public ?DateTimeImmutable $periodEndAt;

    /**
     * @param list<QuoteComponentItem> $items
     * @param list<PreviousBilledItem> $previousBilledItems
     * @param ?list<BundleDiscountRule> $bundleRules Null applies canonical `DEFAULT_BUNDLE_RULES` (`500`/`1000` bps on `^app:`); empty array disables bundle discount.
     */
    public function __construct(
        public string $accountId,
        public string $catalogVersionId,
        public BillingCycle $billingCycle,
        public TaxRegime $sellerTaxRegime,
        DateTimeImmutable $effectiveAt,
        public array $items,
        public array $previousBilledItems = [],
        ?DateTimeImmutable $periodStartAt = null,
        ?DateTimeImmutable $periodEndAt = null,
        public string $currency = 'RUB',
        public bool $softwareRegistryExempt = false,
        public string $previousInvoiceStatus = self::INVOICE_STATUS_SETTLED,
        public ?string $previousInvoiceId = null,
        public ?string $baseRevisionId = null,
        public bool $lockQuote = false,
        public ?int $cycleDiscountBpsOverride = null,
        public ?array $bundleRules = null,
    ) {
        if ($this->accountId === '' || $this->catalogVersionId === '') {
            throw new InvalidArgumentException('TariffQuoteRequest requires non-empty accountId and catalogVersionId.');
        }

        $utc = new DateTimeZone('UTC');
        $this->effectiveAt = $effectiveAt->setTimezone($utc);
        $this->periodStartAt = $periodStartAt?->setTimezone($utc);
        $this->periodEndAt = $periodEndAt?->setTimezone($utc);

        if (($this->periodStartAt === null) !== ($this->periodEndAt === null)) {
            throw new InvalidArgumentException('periodStartAt and periodEndAt must either both be provided or both be null.');
        }

        if ($this->periodStartAt !== null && $this->periodEndAt !== null) {
            $startEpoch = (int) $this->periodStartAt->format('U');
            $endEpoch = (int) $this->periodEndAt->format('U');
            $effEpoch = (int) $this->effectiveAt->format('U');
            if ($endEpoch <= $startEpoch) {
                throw new InvalidArgumentException('periodEndAt must be strictly greater than periodStartAt.');
            }
            if ($effEpoch < $startEpoch || $effEpoch >= $endEpoch) {
                throw new InvalidArgumentException('effectiveAt must lie within [periodStartAt, periodEndAt) in UTC.');
            }
        }

        if (!in_array($this->previousInvoiceStatus, [
            self::INVOICE_STATUS_SETTLED,
            self::INVOICE_STATUS_NET_TERMS,
            self::INVOICE_STATUS_UNPAID,
            self::INVOICE_STATUS_PENDING,
            self::INVOICE_STATUS_NONE,
        ], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported previousInvoiceStatus "%s".', $this->previousInvoiceStatus));
        }

        if ($this->cycleDiscountBpsOverride !== null && ($this->cycleDiscountBpsOverride < 0 || $this->cycleDiscountBpsOverride > 10000)) {
            throw new InvalidArgumentException('cycleDiscountBpsOverride must be between 0 and 10000.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $cycleRaw = $payload['billing_cycle'] ?? 'monthly';
        $cycle = $cycleRaw instanceof BillingCycle ? $cycleRaw : BillingCycle::from((string) $cycleRaw);

        $regimeRaw = $payload['seller_tax_regime'] ?? $payload['tax_regime'] ?? 'vat_22';
        $regime = $regimeRaw instanceof TaxRegime ? $regimeRaw : TaxRegime::from((string) $regimeRaw);

        $effectiveRaw = $payload['effective_at'] ?? 'now';
        $effectiveAt = $effectiveRaw instanceof DateTimeImmutable
            ? $effectiveRaw
            : new DateTimeImmutable((string) $effectiveRaw, new DateTimeZone('UTC'));

        $periodStartRaw = $payload['period_start_at'] ?? null;
        $periodStartAt = $periodStartRaw instanceof DateTimeImmutable
            ? $periodStartRaw
            : (is_string($periodStartRaw) && $periodStartRaw !== '' ? new DateTimeImmutable($periodStartRaw, new DateTimeZone('UTC')) : null);

        $periodEndRaw = $payload['period_end_at'] ?? null;
        $periodEndAt = $periodEndRaw instanceof DateTimeImmutable
            ? $periodEndRaw
            : (is_string($periodEndRaw) && $periodEndRaw !== '' ? new DateTimeImmutable($periodEndRaw, new DateTimeZone('UTC')) : null);

        /** @var list<QuoteComponentItem> $items */
        $items = is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
        /** @var list<PreviousBilledItem> $previousBilled */
        $previousBilled = is_array($payload['previous_billed_items'] ?? null) ? array_values($payload['previous_billed_items']) : [];
        /** @var ?list<BundleDiscountRule> $bundleRules */
        $bundleRules = array_key_exists('bundle_rules', $payload) && is_array($payload['bundle_rules'])
            ? array_values($payload['bundle_rules'])
            : null;

        return new self(
            accountId: (string) ($payload['account_id'] ?? ''),
            catalogVersionId: (string) ($payload['catalog_version_id'] ?? ''),
            billingCycle: $cycle,
            sellerTaxRegime: $regime,
            effectiveAt: $effectiveAt,
            items: $items,
            previousBilledItems: $previousBilled,
            periodStartAt: $periodStartAt,
            periodEndAt: $periodEndAt,
            currency: (string) ($payload['currency'] ?? 'RUB'),
            softwareRegistryExempt: (bool) ($payload['software_registry_exempt'] ?? false),
            previousInvoiceStatus: (string) ($payload['previous_invoice_status'] ?? self::INVOICE_STATUS_SETTLED),
            previousInvoiceId: isset($payload['previous_invoice_id']) ? (string) $payload['previous_invoice_id'] : null,
            baseRevisionId: isset($payload['base_revision_id']) ? (string) $payload['base_revision_id'] : null,
            lockQuote: (bool) ($payload['lock_quote'] ?? false),
            cycleDiscountBpsOverride: isset($payload['cycle_discount_bps_override']) ? (int) $payload['cycle_discount_bps_override'] : null,
            bundleRules: $bundleRules,
        );
    }

    public function isMidCycleProration(): bool
    {
        if ($this->periodStartAt === null || $this->periodEndAt === null) {
            return false;
        }

        return $this->previousBilledItems !== []
            || (int) $this->effectiveAt->format('U') > (int) $this->periodStartAt->format('U');
    }

    public function isPreviousInvoiceUnpaid(): bool
    {
        return in_array($this->previousInvoiceStatus, [self::INVOICE_STATUS_UNPAID, self::INVOICE_STATUS_PENDING], true);
    }

    /**
     * @return list<BundleDiscountRule>
     */
    public function resolvedBundleRules(): array
    {
        return $this->bundleRules ?? self::DEFAULT_BUNDLE_RULES;
    }

    /**
     * @return array<string, mixed>
     */
    public function toCanonicalArray(): array
    {
        $normalizedItems = [];
        foreach ($this->items as $item) {
            $itemRegime = $item['tax_regime'] ?? null;
            $normalizedItems[] = [
                'slot_key' => $item['slot_key'],
                'quantity' => $item['quantity'],
                'tier_mode' => $item['tier_mode'] ?? 'flat_unit',
                'flat_fee_minor' => $item['flat_fee_minor'] ?? 0,
                'tax_category' => $item['tax_category'] ?? TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                'tax_regime' => $itemRegime instanceof TaxRegime ? $itemRegime->value : $itemRegime,
                'revenue_recognition' => $item['revenue_recognition'] ?? TariffQuoteLine::RECOGNITION_RATABLE,
                'seller_ref' => $item['seller_ref'] ?? 'flexcrm',
                'trust_tier' => $item['trust_tier'] ?? 'first_party_core',
                'revenue_share_bps' => $item['revenue_share_bps'] ?? 0,
            ];
        }
        usort($normalizedItems, static fn (array $a, array $b): int => strcmp((string) $a['slot_key'], (string) $b['slot_key']));

        $normalizedPrev = [];
        foreach ($this->previousBilledItems as $prev) {
            $prevRegime = $prev['tax_regime'] ?? null;
            $normalizedPrev[] = [
                'slot_key' => $prev['slot_key'],
                'billed_cycle_minor' => $prev['billed_cycle_minor'],
                'tax_category' => $prev['tax_category'] ?? TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                'tax_regime' => $prevRegime instanceof TaxRegime ? $prevRegime->value : $prevRegime,
                'seller_ref' => $prev['seller_ref'] ?? 'flexcrm',
            ];
        }
        usort($normalizedPrev, static fn (array $a, array $b): int => strcmp((string) $a['slot_key'], (string) $b['slot_key']));

        return [
            'account_id' => $this->accountId,
            'base_revision_id' => $this->baseRevisionId,
            'billing_cycle' => $this->billingCycle->value,
            'catalog_version_id' => $this->catalogVersionId,
            'currency' => $this->currency,
            'effective_at' => $this->effectiveAt->format('Y-m-d\TH:i:s\Z'),
            'items' => $normalizedItems,
            'period_end_at' => $this->periodEndAt?->format('Y-m-d\TH:i:s\Z'),
            'period_start_at' => $this->periodStartAt?->format('Y-m-d\TH:i:s\Z'),
            'previous_billed_items' => $normalizedPrev,
            'previous_invoice_status' => $this->previousInvoiceStatus,
            'seller_tax_regime' => $this->sellerTaxRegime->value,
            'software_registry_exempt' => $this->softwareRegistryExempt,
        ];
    }
}
