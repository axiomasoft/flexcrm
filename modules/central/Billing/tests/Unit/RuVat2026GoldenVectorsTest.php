<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billium\Laravel\CommercialClient;
use Billium\Laravel\LedgerClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Contracts\RlsContextScope;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Domain\Tax\DiscountTaxOrder;
use FlexCrm\Modules\Billing\Domain\Tax\DocumentLineBasis;
use FlexCrm\Modules\Billing\Domain\Tax\Ffd12VatTagMapper;
use FlexCrm\Modules\Billing\Domain\Tax\RuTaxRegime;
use FlexCrm\Modules\Billing\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\Billing\Domain\Tax\RuVatRate;
use FlexCrm\Modules\Billing\Domain\Tax\TaxConvention;
use FlexCrm\Modules\Billing\Domain\Tax\TaxCorrectionRequest;
use FlexCrm\Modules\Billing\Domain\Tax\TaxMode;
use FlexCrm\Modules\Billing\Domain\Tax\TaxResolutionRequest;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshot;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshotKind;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshotRequest;
use FlexCrm\Modules\Billing\Domain\Tax\Transition2025To2026Policy;
use FlexCrm\Modules\Billing\Infrastructure\Tax\RuBillingTaxSnapshotAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Tax\RuDocumentTaxSnapshotAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Tax\SellerTaxProfileRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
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
        $scoped = $this->createMock(RlsContextScope::class);
        $scoped->expects(self::exactly(4))->method('read')->with('installation', 'seller', 'test', null)->willReturn($profile);
        $scopes = $this->createStub(BillingScopeContext::class);
        $scopes->method('current')->willReturn(new BillingScope('tenant', 'installation', 'seller', 'test', 'actor'));
        $repository = new SellerTaxProfileRepository($scoped, $scopes);
        $rating = new RuBillingTaxSnapshotAdapter($repository, $vat);
        $documents = new RuDocumentTaxSnapshotAdapter($repository, $vat);
        $taxPoint = new DateTimeImmutable('2025-12-31T20:59:59.999999Z');
        $request = new TaxResolutionRequest('seller', 'test', 'plan', 'RU', 'RUB', $taxPoint, 'rating-input');
        self::assertSame('0.20', $rating->resolve($request)->rate);

        $inclusive = self::documentRequest('2026-01-01', TaxConvention::Inclusive);
        $snapshot = $documents->resolve($inclusive);
        self::assertSame(180_327_869, $snapshot->taxMinor);
        self::assertSame('2026-01-01', $snapshot->effectiveDate);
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
        $evidence = 'sha256:'.hash('sha256', (new JcsCanonicalizer())->canonicalizeValue(get_object_vars($original), zeroFloat: true));

        $commercial = self::commercialClient([
            'readOccurrence' => ['ratedBasisRef' => 'basis-1'],
            'replayRating' => [
                'basis' => [
                    'components' => [[
                        'input' => [
                            'tax' => [
                                'snapshotRef' => $original->snapshotRef,
                                'kind' => $original->kind->value,
                                'mode' => $original->mode->value,
                                'jurisdiction' => $original->jurisdiction,
                                'taxCode' => $original->taxCode,
                                'rate' => $original->rate,
                                'effectiveDate' => $from->format('Y-m-d\TH:i:s.uP'),
                                'taxPoint' => $point->format('Y-m-d\TH:i:s.uP'),
                                'noTaxReason' => null,
                                'resolver' => $original->resolver,
                                'resolverVersion' => $original->resolverVersion,
                                'inputDigest' => $original->inputDigest,
                                'evidenceDigest' => $original->evidenceDigest,
                            ],
                        ],
                    ]],
                ],
            ],
        ]);
        $scopes = $this->createStub(BillingScopeContext::class);
        $scopes->method('current')->willReturn(new BillingScope('tenant', 'installation', 'seller', 'test', 'actor'));
        $repository = new SellerTaxProfileRepository($this->createStub(RlsContextScope::class), $scopes, $commercial);
        $adapter = new RuBillingTaxSnapshotAdapter($repository, new RuVatCalculator());
        $result = $adapter->resolveCorrection(new TaxCorrectionRequest(
            'seller', 'test', 'occurrence', $original->snapshotRef,
            $point, $evidence, 'RU', $corrected, 'correction-input',
        ));

        self::assertSame('original_rate', $result->treatment);
        self::assertSame('0.05', $result->selected->rate);
        self::assertEquals($point, $result->selected->taxPoint);
        self::assertEquals($corrected, $result->effectiveFrom);
        self::assertSame('correction-input', $result->selected->inputDigest);
    }

    /** @param array<string, array<string, mixed>> $results */
    private static function commercialClient(array $results): CommercialClient
    {
        $clientSeed = str_repeat('11', 32);
        $serverPair = sodium_crypto_sign_keypair();
        $serverSeed = bin2hex(substr(sodium_crypto_sign_secretkey($serverPair), 0, 32));
        $serverPub = bin2hex(sodium_crypto_sign_publickey($serverPair));
        $seedBytes = hex2bin($clientSeed);
        assert(is_string($seedBytes) && $seedBytes !== '');
        $clientPub = bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seedBytes)));
        $serverKeys = new SignatureKeys('server-1', $serverSeed, 'client-1', $clientPub, 'request');

        $http = new Factory();
        $http->fake(static function (Request $request) use ($results, $serverKeys) {
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $operation = $body['query']['operation'];
            $envelope = (new JCS)->canonicalizeValue([
                'schema' => 'commercial.result.v1',
                'installationRef' => 'installation',
                'sellerRef' => 'seller',
                'environment' => 'test',
                'result' => $results[$operation],
            ]);

            return Factory::response($envelope, 200, [
                'Content-Type' => 'application/json',
                SignatureKeys::HEADER => $serverKeys->sign($envelope),
            ]);
        });
        $transport = new SignedTransport($http, 'https://billium.test', 'client-1', $clientSeed, 'server-1', $serverPub, [
            'tenant' => 'tenant',
            'installation_ref' => 'installation',
            'seller_ref' => 'seller',
            'environment' => 'test',
        ]);

        return new CommercialClient(new LedgerClient($transport, 'installation', 'test', 'seller'));
    }

    private static function documentRequest(string $point, TaxConvention $convention): TaxSnapshotRequest
    {
        return new TaxSnapshotRequest(
            'seller', 'test', 'RU', 'RUB', 2, 'half_up', $convention, DiscountTaxOrder::DiscountBeforeTax,
            ['taxPoint' => $point],
            [new DocumentLineBasis('line', 'ru_vat', 1_000_000_000, 0)],
            'document-input',
        );
    }
}
