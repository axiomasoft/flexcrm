<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Documents\Data\DocumentLineBasis;
use Billium\Documents\Data\TaxSnapshotRequest;
use Billium\Documents\Enums\DiscountTaxOrder;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\TaxConvention;
use Billium\Rating\Data\Tax\{TaxCorrectionRequest, TaxResolutionRequest, TaxSnapshot};
use Billium\Rating\Enums\{TaxMode, TaxSnapshotKind};
use Billium\Rating\Internal\Canonical\CanonicalJson;
use DateTimeImmutable;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\Tax\Ffd12VatTagMapper;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuTaxRegime;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatRate;
use FlexCrm\Modules\SaasBilling\Domain\Tax\Transition2025To2026Policy;
use FlexCrm\Modules\SaasBilling\Infrastructure\Tax\RuBillingTaxSnapshotAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Tax\RuDocumentTaxSnapshotAdapter;
use FlexCrm\Modules\SaasBilling\Infrastructure\Tax\SellerTaxProfileRepository;
use PHPUnit\Framework\TestCase;

final class RuVat2026GoldenVectorsTest extends TestCase
{
    public function test_standard_and_reduced_rates_use_exact_minor_units(): void
    {
        $vat = new RuVatCalculator();
        self::assertSame(180_327_869, $vat->split(1_000_000_000, RuVatRate::Standard22, true)['vat']);
        self::assertSame(5_000, $vat->split(105_000, RuVatRate::Usn5, true)['vat']);
        self::assertSame(7_000, $vat->split(107_000, RuVatRate::Usn7, true)['vat']);
        self::assertSame('76.АВ', RuVatRate::Usn5->advanceDeductionAccount());
        self::assertSame('76.АВ', RuVatRate::Usn7->advanceDeductionAccount());
        self::assertSame(['account' => '76.АВ', 'vat' => 5_000], $vat->reducedRateAdvanceDeduction(105_000, 210_000, RuVatRate::Usn5));
        self::assertSame(['account' => '76.АВ', 'vat' => 7_000], $vat->reducedRateAdvanceDeduction(107_000, 107_000, RuVatRate::Usn7));
        self::assertSame(1, $vat->split(10, RuVatRate::Usn5, false)['vat']);

        $tags = new Ffd12VatTagMapper();
        self::assertSame([1, 11, 12, 7, 9, 8, 10, 6], [
            $tags->tag(RuVatRate::Standard20, false), $tags->tag(RuVatRate::Standard22, false),
            $tags->tag(RuVatRate::Standard22, true), $tags->tag(RuVatRate::Usn5, false), $tags->tag(RuVatRate::Usn5, true),
            $tags->tag(RuVatRate::Usn7, false), $tags->tag(RuVatRate::Usn7, true), $tags->tag(RuVatRate::Exempt, true),
        ]);
    }

    public function test_2025_transition_surcharge_and_month_twelve_reconciliation(): void
    {
        $policy = new Transition2025To2026Policy(new RuVatCalculator());
        self::assertSame(['surcharge' => 200_000, 'advanceVat' => 2_000_000, 'supplyVat' => 2_200_000],
            $policy->variantA(12_000_000, new DateTimeImmutable('2025-12-31T21:00:00.000001Z')));
        $months = $policy->variantB(12_000_000);
        self::assertCount(12, $months);
        self::assertSame(180_328, $months[0]['vat']);
        self::assertSame(180_326, $months[11]['vat']);
        self::assertSame(2_163_934, array_sum(array_column($months, 'vat')));
        self::assertSame(12_000_000, array_sum(array_column($months, 'gross')));
        $small = $policy->variantB(36);
        self::assertSame(6, array_sum(array_column($small, 'vat')));
        self::assertGreaterThanOrEqual(0, min(array_column($small, 'vat')));
        $small = $policy->variantB(12);
        self::assertSame(2, array_sum(array_column($small, 'vat')));
        self::assertGreaterThanOrEqual(0, min(array_column($small, 'net')));
    }

    public function test_usn_kopeck_boundaries_and_breach_dates(): void
    {
        $vat = new RuVatCalculator();
        foreach ([2026 => [27_250_000_000, 49_050_000_000], 2027 => [28_825_000_000, 51_885_000_000]] as $year => [$five, $seven]) {
            self::assertSame(RuTaxRegime::UsnExempt, $vat->usnThresholdRegime(2_000_000_000, $year));
            self::assertSame(RuTaxRegime::UsnVat5, $vat->usnThresholdRegime(2_000_000_001, $year));
            self::assertSame(RuTaxRegime::UsnVat5, $vat->usnThresholdRegime($five, $year));
            self::assertSame(RuTaxRegime::UsnVat7, $vat->usnThresholdRegime($five + 1, $year));
            self::assertSame(RuTaxRegime::UsnVat7, $vat->usnThresholdRegime($seven, $year));
            self::assertSame(RuTaxRegime::Standard, $vat->usnThresholdRegime($seven + 1, $year));
        }
        self::assertSame(RuTaxRegime::UsnExempt, $vat->usnThresholdRegime(2_000_000_000, 2029));
        $breach = new DateTimeImmutable('2026-06-21T15:00:00Z');
        self::assertSame('2026-06-01T00:00:00+03:00', $vat->usnThresholdEffectiveFrom(RuTaxRegime::Standard, $breach)->format(DATE_ATOM));
        self::assertSame('2026-07-01T00:00:00+03:00', $vat->usnThresholdEffectiveFrom(RuTaxRegime::UsnVat7, $breach)->format(DATE_ATOM));
        $firstQuarter = new DateTimeImmutable('2026-01-01T00:00:00+03:00');
        self::assertTrue($vat->mayLeaveSpecialUsnRate($firstQuarter, $firstQuarter->modify('+9 months'), firstSpecialElection: true));
        self::assertFalse($vat->mayLeaveSpecialUsnRate($firstQuarter, $firstQuarter->modify('+12 months'), firstSpecialElection: true));
        self::assertTrue($vat->mayLeaveSpecialUsnRate($firstQuarter, $firstQuarter->modify('+36 months'), firstSpecialElection: false));
    }

    public function test_incompatible_adapters_resolve_frozen_tax_points_with_the_original_convention(): void
    {
        $vat = new RuVatCalculator();
        $profile = (object) ['id' => 'seller-profile', 'vat_regime' => 'standard_22',
            'software_registry_exempt' => false, 'valid_from' => '2025-01-01T00:00:00+03:00'];
        $scoped = $this->createMock(RlsContextScopePort::class);
        $scoped->expects(self::exactly(4))->method('read')->with('installation', 'seller', 'test', null)->willReturn($profile);
        $caller = $this->createStub(CallerContext::class);
        $caller->method('current')->willReturn(new Caller('seller', 'test', 'installation', 'actor'));
        $repository = new SellerTaxProfileRepository($scoped, $caller);
        $rating = new RuBillingTaxSnapshotAdapter($repository, $vat);
        $documents = new RuDocumentTaxSnapshotAdapter($repository, $vat);
        $taxPoint = new DateTimeImmutable('2025-12-31T20:59:59.999999Z');
        $request = new TaxResolutionRequest('seller', 'test', 'account', 'RU', 'plan', 'RUB', $taxPoint, 'rating-input');
        self::assertSame('0.20', $rating->resolve($request)->rate);

        $inclusive = self::documentRequest('2026-01-01', TaxConvention::Inclusive);
        $snapshot = $documents->resolve($inclusive);
        self::assertSame(180_327_869, $snapshot->taxMinor);
        self::assertSame('2026-01-01', $snapshot->taxPoint);
        self::assertSame(TaxConvention::Inclusive, $snapshot->convention);
        self::assertSame(TaxConvention::Inclusive, $inclusive->convention);

        $profile->software_registry_exempt = true;
        self::assertSame('ru_nk_149_2_26', $rating->resolve($request)->noTaxReason);
        $exempt = self::documentRequest('2026-05-02', TaxConvention::NoneDeclared);
        $exemption = $documents->resolve($exempt);
        self::assertSame(0, $exemption->taxMinor);
        self::assertSame('ru_nk_149_2_26', $exemption->noTaxReason);
        self::assertSame(TaxConvention::NoneDeclared, $exempt->convention);
    }

    public function test_correction_uses_the_stored_original_tax_snapshot_across_years(): void
    {
        $from = new DateTimeImmutable('2025-01-01T00:00:00+03:00');
        $point = new DateTimeImmutable('2025-12-31T23:59:59.111111+03:00');
        $corrected = new DateTimeImmutable('2026-04-10T00:00:00+03:00');
        $original = new TaxSnapshot('original-rate', TaxSnapshotKind::Standard, TaxMode::Exclusive, 'RU', 'ru_vat',
            '0.05', $from, $point, null, 'flexcrm-ru', '1', 'original-input', 'original-evidence');
        $scoped = $this->createMock(RlsContextScopePort::class);
        $scoped->expects(self::once())->method('read')->with('installation', 'seller', 'test', null)
            ->willReturn((object) ['snapshot' => CanonicalJson::encode($original)]);
        $caller = $this->createStub(CallerContext::class);
        $caller->method('current')->willReturn(new Caller('seller', 'test', 'installation', 'actor'));
        $adapter = new RuBillingTaxSnapshotAdapter(new SellerTaxProfileRepository($scoped, $caller), new RuVatCalculator());
        $result = $adapter->resolveCorrection(new TaxCorrectionRequest('seller', 'test', 'occurrence', $original->snapshotRef,
            CanonicalJson::digest($original), $point, $corrected, 'refund', 'RU', '1000', '800', 'correction-input'));

        self::assertSame('original_rate', $result->treatment);
        self::assertSame('0.05', $result->selectedRate->rate);
        self::assertEquals($point, $result->selectedRate->taxPoint);
        self::assertEquals($corrected, $result->effectiveFrom);
        self::assertSame('correction-input', $result->selectedRate->inputDigest);
    }

    private static function documentRequest(string $point, TaxConvention $convention): TaxSnapshotRequest
    {
        return new TaxSnapshotRequest('seller', 'test', 'finalize', 1, DocumentType::Invoice, 'economic', 1, 'basis',
            'document-input', 'ru-v1', 'RU', 'RUB', 2, $convention, 'half_up', DiscountTaxOrder::DiscountBeforeTax,
            [new DocumentLineBasis('line', 'obligation', 'plan', '1', '10000000.00', 1_000_000_000, 0, 'ru_vat', '0')],
            ['taxPoint' => $point], []);
    }
}
