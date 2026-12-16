<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Billing\Application\Services\StorefrontPricing;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgCatalogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorefrontPricingTest extends TestCase
{
    private const string CATALOG = __DIR__.'/../../../../../architecture/catalogs/tariff-catalog.v2.json';

    public function testSeparatePriceLaddersAndNoPaymentFromAnonymousPreview(): void
    {
        $pricing = new StorefrontPricing(null, self::CATALOG, softwareRegistryExempt: true);
        $catalog = $pricing->catalog();
        self::assertSame(2, $catalog['version_number']);
        self::assertSame(hash_file('sha256', self::CATALOG), $catalog['manifest_sha256']);
        self::assertSame([149000, 129000, 109000, 89000], array_column($catalog['price_bands'], 'unit_price_minor'));
        self::assertArrayNotHasKey('components', $catalog);
        self::assertArrayNotHasKey('features', $catalog);

        $lines = [['seats' => 10], ['seats' => 3, 'edition' => 'standard']];
        $order = $pricing->preview($lines);
        self::assertSame($order, $pricing->preview($lines));
        self::assertNull($order['catalog_version_id']);
        self::assertFalse($order['published']);
        self::assertFalse($order['payment_enabled']);
        self::assertSame('RUB', $order['currency']);
        self::assertSame([1_490_000, 447_000], array_column($order['lines'], 'gross_minor'));
        self::assertSame(1_937_000, $order['net_minor']);
        self::assertSame(0, $order['vat_minor']);
        self::assertSame(1_937_000, $order['gross_minor']);
        self::assertSame(1_877_000, $pricing->preview([['seats' => 13]])['net_minor']);
    }

    public function testCatalogDiscountsAndDefaultTaxAreComputedServerSide(): void
    {
        $pricing = new StorefrontPricing(null, self::CATALOG);
        $monthly = $pricing->preview([['seats' => 10], ['seats' => 3]]);
        self::assertSame(2200, $monthly['vat_bps']);
        self::assertSame(426140, $monthly['vat_minor']);
        self::assertSame(2_363_140, $monthly['gross_minor']);
        self::assertSame(array_sum(array_column($monthly['lines'], 'gross_minor')), $monthly['gross_minor']);
        self::assertSame(1_619_000, $pricing->preview([['seats' => 11]])['net_minor']);
        self::assertSame(4_023_000, $pricing->preview([['seats' => 10]], 'quarterly')['net_minor']);
        $annual = $pricing->preview([['seats' => 10]], 'annual');
        self::assertSame(14_304_000, $annual['net_minor']);
        self::assertSame(['months_multiplier' => 12, 'discount_bps' => 2000], $annual['pricing_terms']['cycle_discount']);
        self::assertSame('vat_22', $annual['pricing_terms']['tax_regime']);
        self::assertSame('plan:base', $annual['pricing_terms']['slot_key']);
    }

    public function testSettledCreditAndFullRenewalForOneCrm(): void
    {
        $pricing = new StorefrontPricing(null, self::CATALOG, softwareRegistryExempt: true);
        $start = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $end = new DateTimeImmutable('2026-05-01T00:00:00Z');
        $change = $pricing->previewSeatIncrease(10, 15, 1_490_000, $start, $end, new DateTimeImmutable('2026-04-16T04:00:00+04:00'));
        self::assertSame(-745000, $change['credit']['gross_minor']);
        self::assertSame(1_067_500, $change['debit']['gross_minor']);
        self::assertSame(322500, $change['gross_minor']);
        self::assertSame(2_135_000, $change['renewal']['gross_minor']);
        self::assertSame('2026-05-01T00:00:00Z', $change['renews_at']);
        self::assertFalse($change['payment_enabled']);

        $midday = $pricing->previewSeatIncrease(10, 15, 1_490_000, $start, $end, new DateTimeImmutable('2026-04-16T12:00:00Z'));
        self::assertSame(311750, $midday['gross_minor']);
        self::assertSame($midday['gross_minor'], $midday['credit']['gross_minor'] + $midday['debit']['gross_minor']);
    }

    public function testPreservesActualPaidPriceAndTaxDuringLeapMonth(): void
    {
        $change = (new StorefrontPricing(null, self::CATALOG))->previewSeatIncrease(
            10, 11, 1_160_000, new DateTimeImmutable('2028-02-01Z'), new DateTimeImmutable('2028-03-01Z'),
            new DateTimeImmutable('2028-02-15Z'), paidTaxRegime: TaxRegime::VatExempt149226,
        );
        self::assertSame(-600000, $change['credit']['net_minor']);
        self::assertSame(0, $change['credit']['vat_minor']);
        self::assertSame(1_619_000, $change['renewal']['net_minor']);
        self::assertSame(356180, $change['renewal']['vat_minor']);
    }

    public function testPeriodEndIsExclusive(): void
    {
        $end = new DateTimeImmutable('2026-05-01Z');
        $this->expectException(DomainProblem::class);
        $unexpected = (new StorefrontPricing(null, self::CATALOG))->previewSeatIncrease(
            10, 11, 1_490_000, new DateTimeImmutable('2026-04-01Z'), $end, $end,
        );
    }

    public function testPublishedOrderRequiresTheMatchingDatabaseVersionAndBands(): void
    {
        $manifest = PgCatalogRepository::loadCatalogManifestFile(self::CATALOG);
        $version = $manifest['version'];
        $base = array_column($manifest['components'], null, 'slot_key')['plan:base'];
        $changed = $base;
        $changed['editions'][0]['price_bands'][1]['unit_price_minor'] = 1;

        $repository = $this->createMock(CatalogRepository::class);
        $repository->expects(self::never())->method('upsertPublishedCatalog');
        $repository->expects(self::exactly(4))->method('findPublishedVersion')->willReturn(
            $version, $version, ['manifest_sha256' => str_repeat('0', 64)] + $version, null,
        );
        $repository->expects(self::exactly(2))->method('findComponentBySlot')
            ->with($version['id'], 'plan:base')->willReturn($base, $changed);
        $pricing = new StorefrontPricing($repository, self::CATALOG);
        $lines = [['seats' => 10], ['seats' => 3]];
        $quote = $pricing->preview($lines);
        self::assertTrue($quote['published']);
        self::assertSame($version['id'], $quote['catalog_version_id']);
        self::assertSame($version['manifest_sha256'], $quote['manifest_sha256']);
        self::assertSame(['min_qty' => 11, 'max_qty' => 50, 'unit_price_minor' => 129000], $quote['pricing_terms']['price_bands'][1]);
        self::assertArrayNotHasKey('id', $quote['pricing_terms']['price_bands'][1]);
        self::assertSame(1_937_000, $quote['net_minor']);
        self::assertFalse($quote['payment_enabled']);
        foreach (['changed bands', 'changed manifest', 'no published version'] as $case) {
            try {
                $unexpected = $pricing->preview($lines);
                self::fail('Accepted '.$case);
            } catch (DomainProblem $failure) {
                self::assertSame('billing.storefront_catalog_unavailable', $failure->errorCode);
            }
        }
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function invalidOrders(): iterable
    {
        yield 'empty' => [[], 'monthly'];
        yield 'unknown billing cycle' => [[['seats' => 10]], 'weekly'];
        yield 'non-list' => [['crm' => ['seats' => 3]], 'monthly'];
        foreach ([null, '10', 0, -1, true, PHP_INT_MAX] as $count) {
            yield 'seat count '.var_export($count, true) => [[['seats' => $count]], 'monthly'];
        }
        foreach (['edition' => 'custom', 'unit_price_minor' => 1, 'account_id' => 'x', 'software_registry_exempt' => true,
            'previous_billed_items' => [], 'lock_quote' => true, 'seller_ref' => 'other'] as $key => $value) {
            yield $key => [[['seats' => 10], ['seats' => 3, $key => $value]], 'monthly'];
        }
    }

    /** @param array<mixed> $lines */
    #[DataProvider('invalidOrders')]
    public function testRejectsUntrustedPricingAndInvalidQuantities(array $lines, string $cycle): void
    {
        $this->expectException(DomainProblem::class);
        $unexpected = (new StorefrontPricing(null, self::CATALOG))->preview($lines, $cycle);
    }
}
