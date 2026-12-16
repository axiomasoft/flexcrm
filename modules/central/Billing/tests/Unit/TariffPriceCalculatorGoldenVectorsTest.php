<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use Brick\Math\BigRational;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\MultiSellerOrderSplitterService;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\MoneyAmount;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\RuFiscal54FzAndEdoAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies all 6 golden kopek vectors (`GV-01..GV-06`) from `S05` §5.3–§5.4 both at the
 * `MoneyAmount::allocateSignedRationals()` rational layer and end-to-end through
 * `HamiltonTariffPriceCalculator::calculate()` (`ADR-N22`, `0` `float`).
 */
final class TariffPriceCalculatorGoldenVectorsTest extends TestCase
{
    /**
     * @param array<string, BigRational> $rationalNetMinor
     * @param array<string, int>         $expectedNet
     * @param list<string>               $taxableKeys
     * @param array<string, int>         $expectedVat
     */
    #[DataProvider('goldenVectorsProvider')]
    public function testHamiltonSignedAllocationAndVatInvariants(
        array $rationalNetMinor,
        array $expectedNet,
        int $expectedTotalNet,
        int $vatRatePercent,
        array $taxableKeys,
        array $expectedVat,
        int $expectedTotalVat,
        int $expectedTotalGross,
    ): void {
        $allocatedNet = MoneyAmount::allocateSignedRationals($rationalNetMinor, 'RUB');

        $netSum = 0;
        foreach ($expectedNet as $key => $expectedMinor) {
            self::assertSame($expectedMinor, $allocatedNet[$key]->minor->toInt(), "Net mismatch for {$key}");
            $netSum += $allocatedNet[$key]->minor->toInt();
        }
        self::assertSame($expectedTotalNet, $netSum, 'Zero-drift invariant: sum(net_i) === T_net');

        $vatInputs = [];
        foreach ($taxableKeys as $key) {
            $vatInputs[$key] = BigRational::of($allocatedNet[$key]->minor)
                ->multipliedBy($vatRatePercent)
                ->dividedBy(100);
        }

        $allocatedVat = $vatRatePercent > 0 && $vatInputs !== []
            ? MoneyAmount::allocateSignedRationals($vatInputs, 'RUB')
            : [];

        $vatSum = 0;
        foreach ($expectedVat as $key => $expectedVatMinor) {
            $actualVat = isset($allocatedVat[$key]) ? $allocatedVat[$key]->minor->toInt() : 0;
            self::assertSame($expectedVatMinor, $actualVat, "VAT mismatch for {$key}");
            $vatSum += $actualVat;
        }
        self::assertSame($expectedTotalVat, $vatSum, 'Zero-drift invariant: sum(vat_i) === T_vat');
        self::assertSame($expectedTotalGross, $netSum + $vatSum, 'Zero-drift invariant: T_gross === T_net + T_vat');
    }

    /** @return iterable<string, array<string, mixed>> */
    public static function goldenVectorsProvider(): iterable
    {
        $f1 = BigRational::of('3331/6480');
        yield 'GV-01 mid-cycle upgrade + VAT 22% (zero drift vs naive +1 kop)' => [
            'rationalNetMinor' => [
                'credit:plan:base' => BigRational::of(-2953600)->multipliedBy($f1),
                'credit:app:construction' => BigRational::of(-475600)->multipliedBy($f1),
                'debit:plan:base' => BigRational::of(4810000)->multipliedBy($f1),
                'debit:app:construction' => BigRational::of(1199200)->multipliedBy($f1),
                'debit:app:accounting' => BigRational::of(1030000)->multipliedBy($f1),
            ],
            'expectedNet' => [
                'credit:plan:base' => -1518278,
                'credit:app:construction' => -244479,
                'debit:plan:base' => 2472548,
                'debit:app:construction' => 616441,
                'debit:app:accounting' => 529464,
            ],
            'expectedTotalNet' => 1855696,
            'vatRatePercent' => 22,
            'taxableKeys' => ['credit:plan:base', 'credit:app:construction', 'debit:plan:base', 'debit:app:construction', 'debit:app:accounting'],
            'expectedVat' => [
                'credit:plan:base' => -334021,
                'credit:app:construction' => -53785,
                'debit:plan:base' => 543960,
                'debit:app:construction' => 135617,
                'debit:app:accounting' => 116482,
            ],
            'expectedTotalVat' => 408253,
            'expectedTotalGross' => 2263949,
        ];

        yield 'GV-02 annual 100-seat graduated + 4-app 10% bundle + 15% cycle + mixed 149-2-26 & 22%' => [
            'rationalNetMinor' => [
                'cycle:plan:base' => BigRational::of(66300000),
                'cycle:app:construction' => BigRational::of(13678200),
                'cycle:app:accounting' => BigRational::of(8151840),
                'cycle:app:hospitality' => BigRational::of(13632300),
                'cycle:app:construction_external' => BigRational::of(5324400),
                'cycle:addon:storage_10gb' => BigRational::of(1785000),
                'pack:ai_credits_1m' => BigRational::of(500000),
            ],
            'expectedNet' => [
                'cycle:plan:base' => 66300000,
                'cycle:app:construction' => 13678200,
                'cycle:app:accounting' => 8151840,
                'cycle:app:hospitality' => 13632300,
                'cycle:app:construction_external' => 5324400,
                'cycle:addon:storage_10gb' => 1785000,
                'pack:ai_credits_1m' => 500000,
            ],
            'expectedTotalNet' => 109371740,
            'vatRatePercent' => 22,
            'taxableKeys' => ['pack:ai_credits_1m'],
            'expectedVat' => ['pack:ai_credits_1m' => 110000],
            'expectedTotalVat' => 110000,
            'expectedTotalGross' => 109481740,
        ];

        yield 'GV-03 Hamilton 3-level deterministic tie-break (rem DESC, |x| DESC, lineKey ASC)' => [
            'rationalNetMinor' => [
                'debit:app:gamma' => BigRational::of('30001/3'),
                'debit:app:beta' => BigRational::of('150001/3'),
                'debit:app:alpha' => BigRational::of('150001/3'),
                'debit:plan:base' => BigRational::of('270002/3'),
            ],
            'expectedNet' => [
                'debit:app:alpha' => 50001,
                'debit:app:beta' => 50000,
                'debit:app:gamma' => 10000,
                'debit:plan:base' => 90001,
            ],
            'expectedTotalNet' => 200002,
            'vatRatePercent' => 22,
            'taxableKeys' => ['debit:app:alpha', 'debit:app:beta', 'debit:app:gamma', 'debit:plan:base'],
            'expectedVat' => [
                'debit:app:alpha' => 11000,
                'debit:app:beta' => 11000,
                'debit:app:gamma' => 2200,
                'debit:plan:base' => 19800,
            ],
            'expectedTotalVat' => 44000,
            'expectedTotalGross' => 244002,
        ];

        $f4 = BigRational::of('19/29');
        yield 'GV-04 negative mid-cycle downgrade (floor -> -infinity, Feb leap 19/29, UKD 5.02)' => [
            'rationalNetMinor' => [
                'credit:app:construction' => BigRational::of(-1490000)->multipliedBy($f4),
                'debit:app:construction' => BigRational::of(745000)->multipliedBy($f4),
                'credit:app:hospitality' => BigRational::of(-1485000)->multipliedBy($f4),
            ],
            'expectedNet' => [
                'credit:app:construction' => -976207,
                'debit:app:construction' => 488104,
                'credit:app:hospitality' => -972931,
            ],
            'expectedTotalNet' => -1461034,
            'vatRatePercent' => 22,
            'taxableKeys' => ['credit:app:construction', 'debit:app:construction', 'credit:app:hospitality'],
            'expectedVat' => [
                'credit:app:construction' => -214765,
                'debit:app:construction' => 107383,
                'credit:app:hospitality' => -214045,
            ],
            'expectedTotalVat' => -321427,
            'expectedTotalGross' => -1782461,
        ];

        $f5 = BigRational::of('367/732');
        yield 'GV-05 366-day leap year co-terming + upon_consumption non-prorated pack + USN 5%' => [
            'rationalNetMinor' => [
                'debit:app:accounting' => BigRational::of(9057600)->multipliedBy($f5),
                'debit:addon:storage_10gb' => BigRational::of(1071000)->multipliedBy($f5),
                'pack:ai_credits_1m' => BigRational::of(250000),
            ],
            'expectedNet' => [
                'debit:app:accounting' => 4541174,
                'debit:addon:storage_10gb' => 536963,
                'pack:ai_credits_1m' => 250000,
            ],
            'expectedTotalNet' => 5328137,
            'vatRatePercent' => 5,
            'taxableKeys' => ['debit:app:accounting', 'debit:addon:storage_10gb', 'pack:ai_credits_1m'],
            'expectedVat' => [
                'debit:app:accounting' => 227059,
                'debit:addon:storage_10gb' => 26848,
                'pack:ai_credits_1m' => 12500,
            ],
            'expectedTotalVat' => 266407,
            'expectedTotalGross' => 5594544,
        ];

        $f6 = BigRational::of('14/31');
        yield 'GV-06 unpaid previous invoice void (0 credit) + partner multi-seller split + VAT 22%' => [
            'rationalNetMinor' => [
                'credit:plan:base' => BigRational::zero(),
                'debit:plan:base' => BigRational::of(790000)->multipliedBy($f6),
                'debit:app:partner_telephony' => BigRational::of(450000)->multipliedBy($f6),
            ],
            'expectedNet' => [
                'credit:plan:base' => 0,
                'debit:plan:base' => 356774,
                'debit:app:partner_telephony' => 203226,
            ],
            'expectedTotalNet' => 560000,
            'vatRatePercent' => 22,
            'taxableKeys' => ['credit:plan:base', 'debit:plan:base', 'debit:app:partner_telephony'],
            'expectedVat' => [
                'credit:plan:base' => 0,
                'debit:plan:base' => 78490,
                'debit:app:partner_telephony' => 44710,
            ],
            'expectedTotalVat' => 123200,
            'expectedTotalGross' => 683200,
        ];
    }

    public function testCatalogV2MidMonthSeatUpgradeKeepsSecondAccountAtItsOwnTier(): void
    {
        $json = file_get_contents(dirname(__DIR__, 5).'/architecture/catalogs/tariff-catalog.v2.json');
        self::assertIsString($json);
        $catalog = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $base = array_column($catalog['components'], null, 'slot_key')['plan:base'];
        $standard = array_column($base['editions'], null, 'edition_code')['standard'];
        $sales = '01940000-0000-7000-8000-000000000108';
        $service = '01940000-0000-7000-8000-000000000109';
        $calculator = new HamiltonTariffPriceCalculator();
        $request = static fn (string $account, int $seats): array => [
            'account_id' => $account,
            'catalog_version_id' => '01940000-0000-7000-8000-000000000201',
            'currency' => $standard['currency'],
            'billing_cycle' => BillingCycle::Monthly,
            'effective_at' => '2026-04-01T00:00:00Z',
            'software_registry_exempt' => true,
            'items' => [[
                ...$standard,
                'slot_key' => $base['slot_key'],
                'tax_category' => $base['tax_category'],
                'quantity' => $seats,
            ]],
        ];

        $paid = $calculator->calculate($request($sales, 10));
        $other = $calculator->calculate($request($service, 3));
        self::assertSame(1_490_000, $paid->totalGross->toInt());
        self::assertSame(447_000, $other->totalGross->toInt());
        self::assertSame(1_937_000, $paid->totalGross->toInt() + $other->totalGross->toInt());

        $change = $calculator->calculate([
            ...$request($sales, 15),
            'period_start_at' => '2026-04-01T00:00:00Z',
            'period_end_at' => '2026-05-01T00:00:00Z',
            'effective_at' => '2026-04-16T00:00:00Z',
            'previous_billed_items' => [[
                'slot_key' => $base['slot_key'],
                'billed_cycle_minor' => $paid->totalNet->toInt(),
            ]],
        ]);
        self::assertSame('1/2', $change->toCanonicalPayload()['proration_factor']);
        self::assertSame(-745_000, $change->line('credit:plan:base')->gross->toInt());
        self::assertSame(1_067_500, $change->line('debit:plan:base')->gross->toInt());
        self::assertSame(322_500, $change->totalGross->toInt());

        $renew = ['effective_at' => '2026-05-01T00:00:00Z'];
        self::assertSame(2_135_000, $calculator->calculate($renew + $request($sales, 15))->totalGross->toInt());
        self::assertSame(447_000, $calculator->calculate($renew + $request($service, 3))->totalGross->toInt());
    }

    public function testGv01EndToEndMidCycleUpgradeSuppressesOneKopekDrift(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $utc = new DateTimeZone('UTC');

        // 30-day April cycle (2,592,000 s), remaining 1,332,400 s -> f_rem = 3331/6480
        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000101',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2026-04-15T13:53:20Z', $utc),
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 1,
                    'tier_mode' => 'none',
                    'flat_fee_minor' => 4810000,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
                [
                    'slot_key' => 'app:construction',
                    'quantity' => 1,
                    'tier_mode' => 'none',
                    'flat_fee_minor' => 1199200,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                    'bundle_discount_eligible' => false,
                ],
                [
                    'slot_key' => 'app:accounting',
                    'quantity' => 1,
                    'tier_mode' => 'none',
                    'flat_fee_minor' => 1030000,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                    'bundle_discount_eligible' => false,
                ],
            ],
            previousBilledItems: [
                [
                    'slot_key' => 'plan:base',
                    'billed_cycle_minor' => 2953600,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
                [
                    'slot_key' => 'app:construction',
                    'billed_cycle_minor' => 475600,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
            ],
            periodStartAt: new DateTimeImmutable('2026-04-01T00:00:00Z', $utc),
            periodEndAt: new DateTimeImmutable('2026-05-01T00:00:00Z', $utc),
        );

        $breakdown = $calculator->calculate($request);

        self::assertSame('3331/6480', $breakdown->prorationFactor?->__toString());
        self::assertSame(-1518278, $breakdown->line('credit:plan:base')->net->toInt());
        self::assertSame(-244479, $breakdown->line('credit:app:construction')->net->toInt());
        self::assertSame(2472548, $breakdown->line('debit:plan:base')->net->toInt());
        self::assertSame(616441, $breakdown->line('debit:app:construction')->net->toInt());
        self::assertSame(529464, $breakdown->line('debit:app:accounting')->net->toInt());

        self::assertSame(1855696, $breakdown->totalNet->toInt());
        self::assertSame(408253, $breakdown->totalVat->toInt());
        self::assertSame(2263949, $breakdown->totalGross->toInt());

        foreach ($breakdown->lines as $line) {
            self::assertFalse($line->discountable, "Proration line {$line->lineKey} must have discountable = false");
        }
    }

    public function testGv02EndToEndAnnualGraduatedBundleAndMixedTax(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $utc = new DateTimeZone('UTC');

        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000102',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Annual,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2026-01-01T00:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 100,
                    'tier_mode' => 'graduated',
                    'flat_fee_minor' => 0,
                    'price_bands' => [
                        ['min_qty' => 1, 'max_qty' => 10, 'unit_price_minor' => 79000],
                        ['min_qty' => 11, 'max_qty' => 50, 'unit_price_minor' => 69000],
                        ['min_qty' => 51, 'max_qty' => null, 'unit_price_minor' => 59000],
                    ],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'app:construction',
                    'quantity' => 10,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 149000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'app:accounting',
                    'quantity' => 2,
                    'tier_mode' => 'flat_unit',
                    'flat_fee_minor' => 490000,
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 199000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'app:hospitality',
                    'quantity' => 15,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 99000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'app:construction_external',
                    'quantity' => 20,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 29000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'addon:storage_10gb',
                    'quantity' => 5,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 35000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'pack:ai_credits_1m',
                    'quantity' => 2,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 250000]],
                    'tax_category' => TaxRegime::CATEGORY_USAGE_METERED_POOL,
                    'revenue_recognition' => TariffQuoteLine::RECOGNITION_UPON_CONSUMPTION,
                ],
            ],
            softwareRegistryExempt: true,
        );

        $breakdown = $calculator->calculate($request);

        self::assertSame(66300000, $breakdown->line('cycle:plan:base')->net->toInt());
        self::assertSame(0, $breakdown->line('cycle:plan:base')->vat->toInt());
        self::assertSame(13678200, $breakdown->line('cycle:app:construction')->net->toInt());
        self::assertSame(8151840, $breakdown->line('cycle:app:accounting')->net->toInt());
        self::assertSame(13632300, $breakdown->line('cycle:app:hospitality')->net->toInt());
        self::assertSame(5324400, $breakdown->line('cycle:app:construction_external')->net->toInt());
        self::assertSame(1785000, $breakdown->line('cycle:addon:storage_10gb')->net->toInt());
        self::assertSame(500000, $breakdown->line('pack:ai_credits_1m')->net->toInt());
        self::assertSame(110000, $breakdown->line('pack:ai_credits_1m')->vat->toInt());
        self::assertSame(610000, $breakdown->line('pack:ai_credits_1m')->gross->toInt());

        self::assertSame(109371740, $breakdown->totalNet->toInt());
        self::assertSame(110000, $breakdown->totalVat->toInt());
        self::assertSame(109481740, $breakdown->totalGross->toInt());
    }

    public function testGv03AllTwentyFourInputPermutationsProduceIdenticalResultAndHash(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $utc = new DateTimeZone('UTC');

        $baseItems = [
            [
                'slot_key' => 'app:gamma',
                'quantity' => 1,
                'tier_mode' => 'none',
                'flat_fee_minor' => 30001,
                'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                'bundle_discount_eligible' => false,
            ],
            [
                'slot_key' => 'app:beta',
                'quantity' => 1,
                'tier_mode' => 'none',
                'flat_fee_minor' => 150001,
                'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                'bundle_discount_eligible' => false,
            ],
            [
                'slot_key' => 'app:alpha',
                'quantity' => 1,
                'tier_mode' => 'none',
                'flat_fee_minor' => 150001,
                'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                'bundle_discount_eligible' => false,
            ],
            [
                'slot_key' => 'plan:base',
                'quantity' => 1,
                'tier_mode' => 'none',
                'flat_fee_minor' => 270002,
                'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
            ],
        ];

        $permutations = $this->permute($baseItems);
        self::assertCount(24, $permutations);

        $referenceHash = null;
        foreach ($permutations as $permItems) {
            // 30-day cycle, 10 days remaining -> f_rem = 1/3
            $request = new TariffQuoteRequest(
                accountId: '01940000-0000-7000-8000-000000000103',
                catalogVersionId: '01940000-0000-7000-8000-000000000201',
                billingCycle: BillingCycle::Monthly,
                sellerTaxRegime: TaxRegime::Vat22,
                effectiveAt: new DateTimeImmutable('2026-04-21T00:00:00Z', $utc),
                items: $permItems,
                periodStartAt: new DateTimeImmutable('2026-04-01T00:00:00Z', $utc),
                periodEndAt: new DateTimeImmutable('2026-05-01T00:00:00Z', $utc),
            );

            $breakdown = $calculator->calculate($request);
            self::assertSame(90001, $breakdown->line('debit:plan:base')->net->toInt());
            self::assertSame(50001, $breakdown->line('debit:app:alpha')->net->toInt());
            self::assertSame(50000, $breakdown->line('debit:app:beta')->net->toInt());
            self::assertSame(10000, $breakdown->line('debit:app:gamma')->net->toInt());
            self::assertSame(200002, $breakdown->totalNet->toInt());
            self::assertSame(44000, $breakdown->totalVat->toInt());
            self::assertSame(244002, $breakdown->totalGross->toInt());

            if ($referenceHash === null) {
                $referenceHash = $breakdown->quoteJcsHash;
            } else {
                self::assertSame($referenceHash, $breakdown->quoteJcsHash, 'Permutation changed quote_jcs_hash');
            }
        }
    }

    public function testGv04NegativeMidCycleDowngradeFloorTowardMinusInfinityAndUkd502(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $fiscal = new RuFiscal54FzAndEdoAdapter();
        $utc = new DateTimeZone('UTC');

        // Leap February 2028 (29 days), 19 days remaining -> f_rem = 19/29
        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000104',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2028-02-11T00:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'app:construction',
                    'quantity' => 5,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 149000]],
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
                [
                    'slot_key' => 'app:hospitality',
                    'quantity' => 0,
                    'min_qty' => 0,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 99000]],
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
            ],
            previousBilledItems: [
                [
                    'slot_key' => 'app:construction',
                    'billed_cycle_minor' => 1490000,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
                [
                    'slot_key' => 'app:hospitality',
                    'billed_cycle_minor' => 1485000,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
            ],
            periodStartAt: new DateTimeImmutable('2028-02-01T00:00:00Z', $utc),
            periodEndAt: new DateTimeImmutable('2028-03-01T00:00:00Z', $utc),
        );

        $breakdown = $calculator->calculate($request);

        self::assertSame('19/29', $breakdown->prorationFactor?->__toString());
        self::assertSame(-976207, $breakdown->line('credit:app:construction')->net->toInt());
        self::assertSame(488104, $breakdown->line('debit:app:construction')->net->toInt());
        self::assertSame(-972931, $breakdown->line('credit:app:hospitality')->net->toInt());
        self::assertSame(-1461034, $breakdown->totalNet->toInt());
        self::assertSame(-321427, $breakdown->totalVat->toInt());
        self::assertSame(-1782461, $breakdown->totalGross->toInt());
        self::assertSame(TariffQuoteBreakdown::DOCUMENT_UKD_502, $breakdown->closingDocumentKind);
        self::assertFalse($breakdown->requiresKktFiscalReceipt('b2c', 'card'));

        $docs = $fiscal->buildSettlementDocuments($breakdown, '01940000-0000-7000-8000-000000000904', 'b2c', 'card');
        self::assertNull($docs['kkt_prepayment_receipt']);
        self::assertNull($docs['kkt_closing_receipt']);
        self::assertSame('ukd_502', $docs['edo_document']['document_kind']);
        self::assertSame('29@', $docs['edo_document']['order_code']);
    }

    public function testGv05LeapYear366DaysNonProratedConsumptionPackAndUsnVat5(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $utc = new DateTimeZone('UTC');

        // 366-day leap year 2028 (31,622,400 s), effective 2028-07-01T12:00:00Z (15,854,400 s left -> 367/732)
        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000105',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Annual,
            sellerTaxRegime: TaxRegime::UsnVat5,
            effectiveAt: new DateTimeImmutable('2028-07-01T12:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'app:accounting',
                    'quantity' => 2,
                    'tier_mode' => 'flat_unit',
                    'flat_fee_minor' => 490000,
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 199000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'addon:storage_10gb',
                    'quantity' => 3,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 35000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'pack:ai_credits_1m',
                    'quantity' => 1,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 250000]],
                    'tax_category' => TaxRegime::CATEGORY_USAGE_METERED_POOL,
                    'revenue_recognition' => TariffQuoteLine::RECOGNITION_UPON_CONSUMPTION,
                ],
            ],
            periodStartAt: new DateTimeImmutable('2028-01-01T00:00:00Z', $utc),
            periodEndAt: new DateTimeImmutable('2029-01-01T00:00:00Z', $utc),
        );

        $breakdown = $calculator->calculate($request);

        self::assertSame('367/732', $breakdown->prorationFactor?->__toString());
        self::assertSame(4541174, $breakdown->line('debit:app:accounting')->net->toInt());
        self::assertSame(227059, $breakdown->line('debit:app:accounting')->vat->toInt());
        self::assertSame(536963, $breakdown->line('debit:addon:storage_10gb')->net->toInt());
        self::assertSame(26848, $breakdown->line('debit:addon:storage_10gb')->vat->toInt());
        self::assertSame(250000, $breakdown->line('pack:ai_credits_1m')->net->toInt());
        self::assertSame(12500, $breakdown->line('pack:ai_credits_1m')->vat->toInt());

        self::assertSame(5328137, $breakdown->totalNet->toInt());
        self::assertSame(266407, $breakdown->totalVat->toInt());
        self::assertSame(5594544, $breakdown->totalGross->toInt());
    }

    public function testGv06UnpaidPreviousInvoiceVoidZeroCreditAndMultiSellerPartnerSplit(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $splitter = new MultiSellerOrderSplitterService();
        $utc = new DateTimeZone('UTC');

        // 31-day January, 14 days remaining (14/31), previous invoice unpaid -> void, credit = 0
        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000106',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2026-01-18T00:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 10,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 79000]],
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                    'seller_ref' => 'flexcrm',
                    'trust_tier' => 'first_party_core',
                ],
                [
                    'slot_key' => 'app:partner_telephony',
                    'quantity' => 10,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 45000]],
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                    'seller_ref' => 'partner_telephony_llc',
                    'trust_tier' => 'verified_partner',
                    'revenue_share_bps' => 2000,
                ],
            ],
            previousBilledItems: [
                [
                    'slot_key' => 'plan:base',
                    'billed_cycle_minor' => 790000,
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
            ],
            periodStartAt: new DateTimeImmutable('2026-01-01T00:00:00Z', $utc),
            periodEndAt: new DateTimeImmutable('2026-02-01T00:00:00Z', $utc),
            previousInvoiceStatus: TariffQuoteRequest::INVOICE_STATUS_UNPAID,
        );

        $breakdown = $calculator->calculate($request);

        self::assertTrue($breakdown->previousInvoiceVoided);
        self::assertSame(0, $breakdown->line('credit:plan:base')->net->toInt());
        self::assertSame(356774, $breakdown->line('debit:plan:base')->net->toInt());
        self::assertSame(78490, $breakdown->line('debit:plan:base')->vat->toInt());
        self::assertSame(203226, $breakdown->line('debit:app:partner_telephony')->net->toInt());
        self::assertSame(44710, $breakdown->line('debit:app:partner_telephony')->vat->toInt());

        self::assertSame(560000, $breakdown->totalNet->toInt());
        self::assertSame(123200, $breakdown->totalVat->toInt());
        self::assertSame(683200, $breakdown->totalGross->toInt());

        $groups = $splitter->split($breakdown);
        self::assertCount(2, $groups);
        self::assertSame(1, $groups[0]['group_number']);
        self::assertSame(0, $groups[0]['platform_fee_minor']);
        self::assertSame(2, $groups[1]['group_number']);
        self::assertSame(203226, $groups[1]['total_net_minor']);
        self::assertSame(40645, $groups[1]['platform_fee_minor']);
        self::assertSame(162581, $groups[1]['partner_net_minor']);
        self::assertSame(203226, $groups[1]['platform_fee_minor'] + $groups[1]['partner_net_minor']);
    }

    public function testVolumeModeTwoAppBundleQuarterlyCycleAndUsnVat7(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $utc = new DateTimeZone('UTC');

        // Volume pricing + 2 apps (500 bps bundle) + Quarterly (m = 3, 500 bps cycle) + usn_vat_7 (7%)
        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000107',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Quarterly,
            sellerTaxRegime: TaxRegime::UsnVat7,
            effectiveAt: new DateTimeImmutable('2026-01-01T00:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'app:construction',
                    'quantity' => 20,
                    'tier_mode' => 'volume',
                    'price_bands' => [
                        ['min_qty' => 1, 'max_qty' => 10, 'unit_price_minor' => 150000],
                        ['min_qty' => 11, 'max_qty' => 50, 'unit_price_minor' => 120000],
                    ],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
                [
                    'slot_key' => 'app:logistics',
                    'quantity' => 10,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [
                        ['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 100000],
                    ],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
            ],
        );

        $breakdown = $calculator->calculate($request);

        // app:construction: 20 * 120_000 = 2_400_000/mo * 3 * 0.95 * 0.95 = 6_498_000
        // app:logistics:    10 * 100_000 = 1_000_000/mo * 3 * 0.95 * 0.95 = 2_707_500
        self::assertSame(6498000, $breakdown->line('cycle:app:construction')->net->toInt());
        self::assertSame(2707500, $breakdown->line('cycle:app:logistics')->net->toInt());
        self::assertSame(9205500, $breakdown->totalNet->toInt());
        // 7% VAT: 9_205_500 * 7 / 100 = 644_385
        self::assertSame(644385, $breakdown->totalVat->toInt());
        self::assertSame(9849885, $breakdown->totalGross->toInt());
    }

    /**
     * @template T
     * @param list<T> $items
     * @return list<list<T>>
     */
    private function permute(array $items): array
    {
        if (count($items) <= 1) {
            return [$items];
        }

        $result = [];
        foreach ($items as $idx => $first) {
            $rest = $items;
            array_splice($rest, $idx, 1);
            foreach ($this->permute(array_values($rest)) as $tail) {
                $result[] = [$first, ...$tail];
            }
        }

        return $result;
    }
}
