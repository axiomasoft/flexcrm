<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\MultiSellerOrderSplitterService;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\MoneyAmount;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\RuFiscal54FzAndEdoAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Vendors\Commerz\CommerzCatalogAndQuoteAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Unit verification for `MultiSellerOrderSplitterService`, `TaxRegime`, `CommerzCatalogAndQuoteAdapter`,
 * and `RuFiscal54FzAndEdoAdapter` (`E6.5` §5 #2, `ADR-N22`, `ADR-N24`, `CF-22`).
 */
final class MultiSellerOrderSplitterAndTaxRegimeTest extends TestCase
{
    public function testIFinaSiblingRoutesToOrderGroup1ZeroCommissionAndVerifiedPartnerRoutesToOrderGroup2(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $splitter = new MultiSellerOrderSplitterService();
        $commerz = new CommerzCatalogAndQuoteAdapter($calculator, $splitter);
        $utc = new DateTimeZone('UTC');

        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000301',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2026-06-01T00:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 10,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 100000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                    'seller_ref' => 'flexcrm',
                    'trust_tier' => 'first_party_core',
                ],
                [
                    'slot_key' => 'app:accounting',
                    'quantity' => 5,
                    'tier_mode' => 'flat_unit',
                    'flat_fee_minor' => 490000,
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 199000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                    'seller_ref' => 'aifina',
                    'trust_tier' => 'first_party_sibling',
                    'revenue_share_bps' => 0,
                ],
                [
                    'slot_key' => 'app:partner_bi',
                    'quantity' => 5,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 80000]],
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                    'seller_ref' => 'partner_bi_vendor',
                    'trust_tier' => 'verified_partner',
                    'revenue_share_bps' => 1500,
                ],
            ],
            softwareRegistryExempt: true,
        );

        $result = $commerz->priceAndSplitBasket($request);
        $groups = $result['order_groups'];

        self::assertCount(2, $groups);

        // OrderGroup #1 contains both FlexCRM (`plan:base`) and 1st-party sibling `iFina` (`aifina` / `app:accounting`) at 0% fee
        $group1 = $groups[0];
        self::assertSame(1, $group1['group_number']);
        self::assertSame('first_party', $group1['group_kind']);
        self::assertSame(0, $group1['revenue_share_bps']);
        self::assertSame(0, $group1['platform_fee_minor']);
        self::assertSame(0, $group1['partner_net_minor']);
        $group1Slots = array_column($group1['lines'], 'slot_key');
        self::assertContains('plan:base', $group1Slots);
        self::assertContains('app:accounting', $group1Slots);

        // OrderGroup #2 contains verified_partner (`app:partner_bi`) with 15% (1500 bps) commission
        $group2 = $groups[1];
        self::assertSame(2, $group2['group_number']);
        self::assertSame('verified_partner', $group2['group_kind']);
        self::assertSame('partner_bi_vendor', $group2['seller_ref']);
        self::assertSame(1500, $group2['revenue_share_bps']);
        self::assertSame($group2['total_net_minor'], $group2['platform_fee_minor'] + $group2['partner_net_minor']);
        self::assertGreaterThan(0, $group2['platform_fee_minor']);
    }

    public function testPromotionAppliesStrictlyToDiscountableLinesAndIgnoresProrationLines(): void
    {
        $splitter = new MultiSellerOrderSplitterService();
        $utc = new DateTimeZone('UTC');

        $cycleLine = new TariffQuoteLine(
            lineKey: 'cycle:plan:base',
            slotKey: 'plan:base',
            lineKind: TariffQuoteLine::KIND_CYCLE,
            quantity: 10,
            monthlyBaseMinor: MoneyAmount::ofMinor(1000000)->minor,
            cyclePriceMinor: \Brick\Math\BigRational::of(1000000),
            exactNetMinor: \Brick\Math\BigRational::of(1000000),
            net: MoneyAmount::ofMinor(1000000),
            vat: MoneyAmount::ofMinor(220000),
            gross: MoneyAmount::ofMinor(1220000),
            taxRegime: TaxRegime::Vat22,
            taxCategory: TaxRegime::CATEGORY_STANDARD_SERVICE,
            revenueRecognition: TariffQuoteLine::RECOGNITION_RATABLE,
            discountable: true,
        );

        $prorationLine = new TariffQuoteLine(
            lineKey: 'debit:app:construction',
            slotKey: 'app:construction',
            lineKind: TariffQuoteLine::KIND_PRORATION_DEBIT,
            quantity: 5,
            monthlyBaseMinor: MoneyAmount::ofMinor(500000)->minor,
            cyclePriceMinor: \Brick\Math\BigRational::of(500000),
            exactNetMinor: \Brick\Math\BigRational::of(250000),
            net: MoneyAmount::ofMinor(250000),
            vat: MoneyAmount::ofMinor(55000),
            gross: MoneyAmount::ofMinor(305000),
            taxRegime: TaxRegime::Vat22,
            taxCategory: TaxRegime::CATEGORY_STANDARD_SERVICE,
            revenueRecognition: TariffQuoteLine::RECOGNITION_RATABLE,
            discountable: false,
        );

        $breakdown = new TariffQuoteBreakdown(
            quoteId: null,
            accountId: '01940000-0000-7000-8000-000000000302',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            baseRevisionId: null,
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            currency: 'RUB',
            effectiveAt: new DateTimeImmutable('2026-06-01T00:00:00Z', $utc),
            prorationAnchorAt: null,
            prorationFactor: null,
            lines: [
                'cycle:plan:base' => $cycleLine,
                'debit:app:construction' => $prorationLine,
            ],
            subtotalNet: MoneyAmount::ofMinor(1250000),
            discountMinor: MoneyAmount::zero(),
            prorationNet: MoneyAmount::ofMinor(250000),
            totalNet: MoneyAmount::ofMinor(1250000),
            totalVat: MoneyAmount::ofMinor(275000),
            totalGross: MoneyAmount::ofMinor(1525000),
            quoteJcsHash: str_repeat('a', 64),
        );

        // Apply 10% (1000 bps) promotion: cycle:plan:base -> 900,000, while debit:app:construction stays 250,000!
        $promoted = $splitter->applyPromotionToDiscountableLines($breakdown, 1000);

        self::assertSame(900000, $promoted->line('cycle:plan:base')->net->toInt());
        self::assertSame(250000, $promoted->line('debit:app:construction')->net->toInt());
        self::assertSame(1150000, $promoted->totalNet->toInt());
        self::assertSame(253000, $promoted->totalVat->toInt());
        self::assertSame(1403000, $promoted->totalGross->toInt());
    }

    public function testMixingSoftwareLicenseAndTaxableServiceInSingleSkuThrowsDomainProblem(): void
    {
        $splitter = new MultiSellerOrderSplitterService();

        try {
            $splitter->assertValidSkuTaxCategory([
                'slot_key' => 'addon:implementation_bundle',
                'tax_categories' => [
                    TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                    TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
            ]);
            self::fail('Expected DomainProblem(billing.mixed_tax_category_forbidden) was not thrown.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.mixed_tax_category_forbidden', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        $calculator = new HamiltonTariffPriceCalculator();
        $request = new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000303',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: new DateTimeImmutable('2026-06-01T00:00:00Z', new DateTimeZone('UTC')),
            items: [
                [
                    'slot_key' => 'addon:mixed_sku',
                    'quantity' => 1,
                    'tier_mode' => 'none',
                    'flat_fee_minor' => 100000,
                    'tax_category' => 'ru_registry_software_license+taxable_standard_service',
                ],
            ],
        );

        $this->expectException(DomainProblem::class);
        try {
            $unused = $calculator->calculate($request);
            unset($unused);
        } catch (DomainProblem $problem) {
            self::assertSame('billing.mixed_tax_category_forbidden', $problem->errorCode);
            throw $problem;
        }
    }

    public function test54FzB2bExemptionCardTwoStageTag1215AndUpd503Statuses(): void
    {
        $calculator = new HamiltonTariffPriceCalculator();
        $fiscal = new RuFiscal54FzAndEdoAdapter();
        $utc = new DateTimeZone('UTC');

        // 1. VAT-exempt software license -> UPD 5.03 status 2, B2B wire -> null KKT, Card -> 2-stage KKT with tag 1215
        $exemptBreakdown = $calculator->calculate(new TariffQuoteRequest(
            accountId: '01940000-0000-7000-8000-000000000304',
            catalogVersionId: '01940000-0000-7000-8000-000000000201',
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::VatExempt149226,
            effectiveAt: new DateTimeImmutable('2026-06-01T00:00:00Z', $utc),
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 5,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 100000]],
                    'tax_category' => TaxRegime::CATEGORY_SOFTWARE_LICENSE,
                ],
            ],
            softwareRegistryExempt: true,
        ));

        $b2bWireDocs = $fiscal->buildSettlementDocuments($exemptBreakdown, '01940000-0000-7000-8000-000000000910', 'b2b', 'bank_wire');
        self::assertNull($b2bWireDocs['kkt_prepayment_receipt']);
        self::assertNull($b2bWireDocs['kkt_closing_receipt']);
        self::assertSame('970@', $b2bWireDocs['edo_document']['order_code']);
        self::assertSame(2, $b2bWireDocs['edo_document']['status']);

        $cardDocs = $fiscal->buildSettlementDocuments($exemptBreakdown, '01940000-0000-7000-8000-000000000911', 'b2c', 'card');
        self::assertNotNull($cardDocs['kkt_prepayment_receipt']);
        self::assertNotNull($cardDocs['kkt_closing_receipt']);
        self::assertSame(1, $cardDocs['kkt_prepayment_receipt'][1214]);
        self::assertSame(4, $cardDocs['kkt_closing_receipt'][1214]);
        self::assertSame('500000', $cardDocs['kkt_closing_receipt'][1215]);

        // 2. Taxable service (VAT 22%) -> UPD 5.03 status 1
        self::assertSame(1, TaxRegime::Vat22->upd503Status());
        self::assertSame(2, TaxRegime::VatExempt149226->upd503Status());
    }
}
