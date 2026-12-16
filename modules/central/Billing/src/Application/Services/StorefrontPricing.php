<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\MoneyAmount;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use JsonException;

/** Read-only base plan pricing. A missing repository selects the offline storefront. */
final readonly class StorefrontPricing
{
    private HamiltonTariffPriceCalculator $calculator;

    public function __construct(
        private ?CatalogRepository $catalog,
        private string $catalogPath,
        private bool $softwareRegistryExempt = false,
        private bool $paymentEnabled = false,
    ) {
        // No persistence or invoice adapters are available to guest requests.
        $this->calculator = new HamiltonTariffPriceCalculator();
    }

    /** @return array<string, mixed> */
    #[\NoDiscard]
    public function catalog(): array
    {
        $raw = is_readable($this->catalogPath) ? file_get_contents($this->catalogPath) : false;
        if ($raw === false) {
            throw self::unavailable();
        }
        try {
            $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::unavailable();
        }
        if (($manifest['schema_version'] ?? null) !== '2.0' || ($manifest['currency'] ?? null) !== 'RUB'
            || !is_int($manifest['version_number'] ?? null) || !is_array($manifest['components'] ?? null)) {
            throw self::unavailable();
        }

        $base = array_column($manifest['components'], null, 'slot_key')['plan:base'] ?? [];
        $terms = self::baseTerms($base);
        $digest = hash('sha256', $raw);
        $version = $this->catalog?->findPublishedVersion();
        if ($this->catalog !== null) {
            if ($version === null || $version['status'] !== 'published' || !UuidV7::isValid($version['id'])
                || $version['version_number'] !== $manifest['version_number']
                || $version['schema_version'] !== $manifest['schema_version']
                || !hash_equals($digest, $version['manifest_sha256'])) {
                throw self::unavailable();
            }

            $published = $this->catalog->findComponentBySlot($version['id'], 'plan:base');
            if ($published === null || $published['catalog_version_id'] !== $version['id']
                || self::baseTerms($published) !== $terms) {
                throw self::unavailable();
            }
        }

        $edition = array_column($base['editions'], null, 'edition_code')['standard'];
        if (($edition['proration_eligible'] ?? null) !== true || ($edition['cycle_discount_eligible'] ?? null) !== true) {
            throw self::unavailable();
        }
        $cycles = [];
        foreach ($terms['billing_cycles'] as $name) {
            $cycle = BillingCycle::tryFrom($name);
            $rule = $manifest['cycle_discounts'][$name] ?? [];
            if ($cycle === null || ($rule['months_multiplier'] ?? null) !== $cycle->monthsMultiplier()
                || !is_int($rule['discount_bps'] ?? null) || $rule['discount_bps'] < 0 || $rule['discount_bps'] > 10000) {
                throw self::unavailable();
            }
            $cycles[$name] = ['months_multiplier' => $cycle->monthsMultiplier(), 'discount_bps' => $rule['discount_bps']];
        }
        unset($terms['billing_cycles']);

        return [
            'catalog_version_id' => $version['id'] ?? null,
            'version_number' => $manifest['version_number'],
            'manifest_sha256' => $digest,
            'published' => $version !== null,
            'payment_enabled' => $this->paymentEnabled,
            'currency' => 'RUB',
            'vat_bps' => $this->softwareRegistryExempt ? 0 : TaxRegime::Vat22->vatRateBps(),
            'cycle_discounts' => $cycles,
        ] + $terms;
    }

    /**
     * @param array<mixed> $lines Each CRM starts its own graduated price ladder.
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function preview(array $lines, string $billingCycle = 'monthly'): array
    {
        if ($lines === [] || !array_is_list($lines)) {
            throw self::invalid();
        }
        $terms = $this->catalog();
        $priced = [];
        $net = $vat = MoneyAmount::zero();
        foreach ($lines as $line) {
            if (!is_array($line) || array_diff_key($line, ['seats' => true, 'edition' => true]) !== []
                || (array_key_exists('edition', $line) && $line['edition'] !== $terms['edition'])
                || !is_int($line['seats'] ?? null)) {
                throw self::invalid();
            }
            $quote = $this->quote($terms, $billingCycle, $line['seats']);
            $priced[] = ['seats' => $line['seats'], 'edition' => $terms['edition']] + self::amounts($quote->totalNet, $quote->totalVat);
            $net = $net->plus($quote->totalNet);
            $vat = $vat->plus($quote->totalVat);
        }

        return self::summary($terms, $billingCycle) + self::amounts($net, $vat) + ['lines' => $priced];
    }

    /**
     * Use the settled base line and service interval from the server's billing record.
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function previewSeatIncrease(
        int $currentSeats,
        int $newSeats,
        int $paidNetMinor,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        DateTimeImmutable $effectiveAt,
        string $billingCycle = 'monthly',
        ?TaxRegime $paidTaxRegime = null,
    ): array {
        if ($currentSeats < 1 || $newSeats <= $currentSeats || $paidNetMinor <= 0
            || $effectiveAt->getTimestamp() < $periodStart->getTimestamp()
            || $effectiveAt->getTimestamp() >= $periodEnd->getTimestamp()) {
            throw self::invalid();
        }
        $terms = $this->catalog();
        $renewal = $this->quote($terms, $billingCycle, $newSeats);
        $change = $this->quote($terms, $billingCycle, $newSeats, $effectiveAt, $periodStart, $periodEnd, $paidNetMinor, $paidTaxRegime);
        $credit = $change->line('credit:plan:base');
        $debit = $change->line('debit:plan:base');

        return self::summary($terms, $billingCycle) + self::amounts($change->totalNet, $change->totalVat) + [
            'current_seats' => $currentSeats,
            'seats' => $newSeats,
            'credit' => self::amounts($credit->net, $credit->vat),
            'debit' => self::amounts($debit->net, $debit->vat),
            'renewal' => self::amounts($renewal->totalNet, $renewal->totalVat),
            'renews_at' => $periodEnd->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** @param array<string, mixed> $terms */
    private function quote(
        array $terms,
        string $cycle,
        int $seats,
        ?DateTimeImmutable $effectiveAt = null,
        ?DateTimeImmutable $start = null,
        ?DateTimeImmutable $end = null,
        ?int $paidNetMinor = null,
        ?TaxRegime $paidTaxRegime = null,
    ): TariffQuoteBreakdown {
        if (!isset($terms['cycle_discounts'][$cycle]) || $seats < 1 || $seats > 2_147_483_647) {
            throw self::invalid();
        }

        return $this->calculator->calculate(new TariffQuoteRequest(
            accountId: 'storefront-preview',
            catalogVersionId: $terms['catalog_version_id'] ?? $terms['manifest_sha256'],
            billingCycle: BillingCycle::from($cycle),
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: $effectiveAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
            items: [[
                'slot_key' => 'plan:base',
                'edition_code' => $terms['edition'],
                'quantity' => $seats,
                'tier_mode' => $terms['tier_mode'],
                'flat_fee_minor' => $terms['flat_fee_minor'],
                'min_qty' => $terms['min_qty'],
                'max_qty' => $terms['max_qty'],
                'unit_step' => $terms['unit_step'],
                'price_bands' => $terms['price_bands'],
            ]],
            previousBilledItems: $paidNetMinor === null ? [] : [[
                'slot_key' => 'plan:base',
                'billed_cycle_minor' => $paidNetMinor,
                'tax_regime' => $paidTaxRegime,
            ]],
            periodStartAt: $start,
            periodEndAt: $end,
            softwareRegistryExempt: $this->softwareRegistryExempt,
            cycleDiscountBpsOverride: $terms['cycle_discounts'][$cycle]['discount_bps'],
        ));
    }

    /** @param array<string, mixed> $base @return array<string, mixed> */
    private static function baseTerms(array $base): array
    {
        $edition = array_column($base['editions'] ?? [], null, 'edition_code')['standard'] ?? null;
        if (($base['slot_key'] ?? null) !== 'plan:base' || ($base['availability_status'] ?? null) !== 'ga'
            || ($base['tax_category'] ?? null) !== TaxRegime::CATEGORY_SOFTWARE_LICENSE
            || ($base['revenue_recognition'] ?? null) !== 'ratable_over_period'
            || ($edition['currency'] ?? null) !== 'RUB' || ($edition['tier_mode'] ?? null) !== 'graduated'
            || empty($edition['price_bands']) || empty($edition['billing_cycles'])) {
            throw self::unavailable();
        }
        $bands = [];
        $next = 1;
        foreach ($edition['price_bands'] as $band) {
            if ($next === null || $band['min_qty'] !== $next
                || ($band['max_qty'] !== null && $band['max_qty'] < $next)
                || !is_int($band['unit_price_minor']) || $band['unit_price_minor'] < 0) {
                throw self::unavailable();
            }
            $bands[] = [
                'min_qty' => $band['min_qty'],
                'max_qty' => $band['max_qty'],
                'unit_price_minor' => $band['unit_price_minor'],
            ];
            $next = $band['max_qty'] === null ? null : $band['max_qty'] + 1;
        }
        if ($next !== null && ($edition['max_qty'] === null || $next <= $edition['max_qty'])) {
            throw self::unavailable();
        }

        return [
            'slot_key' => $base['slot_key'],
            'title_ru' => $base['title_ru'],
            'edition' => $edition['edition_code'],
            'min_qty' => $edition['min_qty'],
            'max_qty' => $edition['max_qty'],
            'unit_step' => $edition['unit_step'],
            'tier_mode' => $edition['tier_mode'],
            'flat_fee_minor' => $edition['flat_fee_minor'],
            'price_bands' => $bands,
            'billing_cycles' => $edition['billing_cycles'],
        ];
    }

    /** @param array<string, mixed> $terms @return array<string, mixed> */
    private static function summary(array $terms, string $cycle): array
    {
        $pricing = array_intersect_key($terms, array_flip([
            'slot_key', 'edition', 'currency', 'vat_bps', 'tier_mode', 'flat_fee_minor', 'price_bands', 'min_qty', 'max_qty', 'unit_step',
        ])) + [
            'billing_cycle' => $cycle,
            'cycle_discount' => $terms['cycle_discounts'][$cycle],
            'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
            'tax_regime' => ($terms['vat_bps'] === 0 ? TaxRegime::VatExempt149226 : TaxRegime::Vat22)->value,
            'revenue_recognition' => 'ratable_over_period',
            'proration_unit' => 'utc_seconds',
        ];

        return array_intersect_key($terms, array_flip([
            'catalog_version_id', 'version_number', 'manifest_sha256', 'published', 'payment_enabled', 'currency', 'vat_bps',
        ])) + ['billing_cycle' => $cycle, 'pricing_terms' => $pricing];
    }

    /** @return array{net_minor: int, vat_minor: int, gross_minor: int} */
    private static function amounts(MoneyAmount $net, MoneyAmount $vat): array
    {
        return ['net_minor' => $net->toInt(), 'vat_minor' => $vat->toInt(), 'gross_minor' => $net->plus($vat)->toInt()];
    }

    private static function unavailable(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Unavailable, 'billing.storefront_catalog_unavailable', 'The current base plan cannot be verified.');
    }

    private static function invalid(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Validation, 'billing.invalid_storefront_selection', 'Select a supported billing cycle and a positive integer seat count per CRM.');
    }
}
