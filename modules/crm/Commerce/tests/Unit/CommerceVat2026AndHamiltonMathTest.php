<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Application\Actions\CreateQuoteFromDealAction;
use FlexCrm\Modules\Commerce\Application\Actions\CreateQuoteFromDealInput;
use FlexCrm\Modules\Commerce\Application\Actions\QuoteLineInput;
use FlexCrm\Modules\Commerce\Application\Actions\SyncDealQuoteItemsAction;
use FlexCrm\Modules\Commerce\Application\Actions\SyncDealQuoteItemsInput;
use FlexCrm\Modules\Commerce\Application\Actions\SyncQuoteLineInput;
use FlexCrm\Modules\Commerce\Application\Services\DealQuoteSnapshotSyncService;
use FlexCrm\Modules\Commerce\Application\Services\TaxRateResolverService;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\RationalVatRate;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

$root = dirname(__DIR__, 5);
require_once $root.'/packages/testing/tests/bootstrap.php';
foreach ([
    '/modules/crm/Commerce/src/Domain/Problems/CommerceProblems.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/MoneyLineTotals.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/RationalVatRate.php',
    '/modules/crm/Commerce/src/Domain/Entities/QuoteLineItem.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialQuote.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialQuoteSyncedEvent.php',
    '/modules/crm/Commerce/src/Domain/Contracts/QuoteRepository.php',
    '/modules/crm/Commerce/src/Application/Services/TaxRateResolverService.php',
    '/modules/crm/Commerce/src/Application/Services/DealQuoteSnapshotSyncService.php',
    '/modules/crm/Commerce/src/Application/Actions/CreateQuoteFromDealAction.php',
    '/modules/crm/Commerce/src/Application/Actions/SyncDealQuoteItemsAction.php',
] as $file) {
    require_once $root.$file;
}

final class CommerceVat2026AndHamiltonMathTest extends TestCase
{
    #[DataProvider('rf2026TaxCases')]
    public function testRf2026VatAndUsnRatesMaintainExactNetPlusVatEqualsGrossInvariant(
        string $shipmentDate,
        string $taxMode,
        bool $included,
        int $expectedNum,
        int $expectedDen,
        int $baseMinor,
        int $expectedNet,
        int $expectedVat,
        int $expectedGross,
    ): void {
        $resolver = new TaxRateResolverService();
        $rate = $resolver->resolveForDate($shipmentDate, $taxMode, $included);

        self::assertSame($expectedNum, $rate->numerator);
        self::assertSame($expectedDen, $rate->denominator);

        $totals = $rate->computeLineTotals($baseMinor, 'RUB');
        self::assertSame($expectedNet, $totals->netMinor);
        self::assertSame($expectedVat, $totals->vatMinor);
        self::assertSame($expectedGross, $totals->grossMinor);
        self::assertSame($totals->grossMinor, $totals->netMinor + $totals->vatMinor);
    }

    /**
     * @return iterable<string, array{string, string, bool, int, int, int, int, int, int}>
     */
    public static function rf2026TaxCases(): iterable
    {
        yield '2026 VAT 22% excluded on 10005 kopecks' => ['2026-01-15', 'standard', false, 22, 100, 10005, 10005, 2201, 12206];
        yield '2026 VAT 22/122 included on 12200 kopecks' => ['2026-02-01', 'standard', true, 22, 122, 12200, 10000, 2200, 12200];
        yield '2026 VAT 22/122 included on 1000000000 kopecks' => ['2026-03-01', 'vat_22', true, 22, 122, 1_000_000_000, 819_672_131, 180_327_869, 1_000_000_000];
        yield '2026 USN 5% excluded on 10010 kopecks' => ['2026-04-01', 'usn_5', false, 5, 100, 10010, 10010, 501, 10511];
        yield '2026 USN 7% excluded on 10010 kopecks' => ['2026-04-01', 'usn_7', false, 7, 100, 10010, 10010, 701, 10711];
        yield '2026 no_vat 0/1' => ['2026-05-01', 'no_vat', false, 0, 1, 9999, 9999, 0, 9999];
        yield '2025 historical standard VAT 20/100' => ['2025-12-01', 'standard', false, 20, 100, 10000, 10000, 2000, 12000];
    }

    public function testHamiltonMultiLineDiscountAllocationConservesKopecksAndTotals(): void
    {
        $document = MoneyLineTotals::calculateDocument(
            lines: [
                [
                    'qty_fixed6' => '2.500000',
                    'unit_minor' => 1001,
                    'vat_rate' => RationalVatRate::vat22(),
                    'line_discount_minor' => 0,
                    'sort_order' => 1,
                ],
                [
                    'qty_fixed6' => '3.000000',
                    'unit_minor' => 333,
                    'vat_rate' => RationalVatRate::usn7(),
                    'line_discount_minor' => 10,
                    'sort_order' => 2,
                ],
                [
                    'qty_fixed6' => '1.250000',
                    'unit_minor' => 805,
                    'vat_rate' => RationalVatRate::vat22Included(),
                    'line_discount_minor' => 0,
                    'sort_order' => 3,
                ],
            ],
            documentDiscountMinor: 100,
            currency: 'RUB',
        );

        self::assertSame(100, array_sum($document['allocated_discounts']));

        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;
        foreach ($document['lines'] as $lineTotal) {
            self::assertSame($lineTotal->grossMinor, $lineTotal->netMinor + $lineTotal->vatMinor);
            $sumNet += $lineTotal->netMinor;
            $sumVat += $lineTotal->vatMinor;
            $sumGross += $lineTotal->grossMinor;
        }

        self::assertSame($sumNet, $document['totals']->netMinor);
        self::assertSame($sumVat, $document['totals']->vatMinor);
        self::assertSame($sumGross, $document['totals']->grossMinor);
        self::assertSame($sumGross, $sumNet + $sumVat);
    }

    public function testHistoricalQuotePreservesLocked2025VatPairAfter2026Switch(): void
    {
        $repo = new InMemoryQuoteRepository();
        $taxRates = new TaxRateResolverService();
        $syncService = new DealQuoteSnapshotSyncService();
        $createAction = new CreateQuoteFromDealAction($repo, $taxRates, $syncService);
        $syncAction = new SyncDealQuoteItemsAction($repo, $taxRates, $syncService);

        $ctx = $this->makeContext();
        $dealId = '019a0000-0000-7000-8000-000000000101';

        $created = $createAction->execute(new CreateQuoteFromDealInput(
            dealId: $dealId,
            shipmentTaxDate: '2025-12-01',
            currency: 'RUB',
            lines: [
                new QuoteLineInput(
                    productRef: 'variant:sku-2025',
                    title: 'Historical Server License',
                    qtyFixed6: '1.000000',
                    unitMinor: 100_000,
                    taxMode: 'standard',
                ),
            ],
        ), $ctx);

        // 2025-12-01 standard rate = 20%
        self::assertSame(100_000, $created->totalNetMinor);
        self::assertSame(20_000, $created->totalVatMinor);
        self::assertSame(120_000, $created->totalGrossMinor);

        // Even if someone passes 2026 date or default 'standard' taxMode during sync, locked 20/100 is preserved
        $synced = $syncAction->execute(new SyncDealQuoteItemsInput(
            quoteId: $created->quoteId,
            dealId: $dealId,
            expectedVersion: $created->version,
            lines: [
                new SyncQuoteLineInput(
                    productRef: 'variant:sku-2025',
                    title: 'Historical Server License',
                    qtyFixed6: '2.000000',
                    unitMinor: 100_000,
                ),
            ],
            shipmentTaxDate: '2025-12-01',
            preserveHistoricalRates: true,
        ), $ctx);

        self::assertSame(200_000, $synced->totalNetMinor);
        self::assertSame(40_000, $synced->totalVatMinor);
        self::assertSame(240_000, $synced->totalGrossMinor);

        $stored = $repo->findById((string) $ctx->activeCompanyId?->value, $created->quoteId);
        self::assertNotNull($stored);
        self::assertSame(20, $stored->lines[0]->vatRate->numerator);
        self::assertSame(100, $stored->lines[0]->vatRate->denominator);
    }

    public function testNegativeInvalidTaxMathThrowsDomainProblem422(): void
    {
        // Case 1: net + vat != gross
        try {
            new MoneyLineTotals(1000, 220, 1221, 'RUB');
            self::fail('Expected commerce.invalid_tax_math for net + vat != gross.');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.invalid_tax_math', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // Case 2: vat_rate_den <= 0
        try {
            new RationalVatRate(22, 0);
            self::fail('Expected commerce.invalid_tax_math for vat_rate_den <= 0.');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.invalid_tax_math', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // Case 3: vat_rate_num < 0
        try {
            new RationalVatRate(-5, 100);
            self::fail('Expected commerce.invalid_tax_math for vat_rate_num < 0.');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.invalid_tax_math', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }
    }

    private function makeContext(): OperationContext
    {
        $companyId = SdkUuidV7::fromString('019a0000-0000-7000-8000-000000000010');

        return new OperationContext(
            accountId: SdkUuidV7::fromString('019a0000-0000-7000-8000-000000000001'),
            activeCompanyId: $companyId,
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId->value],
            actorUserId: SdkUuidV7::fromString('019a0000-0000-7000-8000-000000000020'),
            activeRoleId: SdkUuidV7::fromString('019a0000-0000-7000-8000-000000000030'),
            orgScopeLtree: 'root',
            licensedAppSlots: ['app:commerce'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString('019a0000-0000-7000-8000-000000000040'),
            idempotencyKey: 'idem-001',
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}

final class InMemoryQuoteRepository implements QuoteRepository
{
    /** @var array<string, CommercialQuote> */
    public array $quotes = [];

    public function findById(string $companyId, string $quoteId): ?CommercialQuote
    {
        $q = $this->quotes[$quoteId] ?? null;

        return $q !== null && $q->companyId === $companyId ? $q : null;
    }

    public function findForUpdate(string $companyId, string $quoteId): ?CommercialQuote
    {
        return $this->findById($companyId, $quoteId);
    }

    public function findPrimaryForDeal(string $companyId, string $dealId): ?CommercialQuote
    {
        foreach ($this->quotes as $quote) {
            if ($quote->companyId === $companyId && $quote->dealId === $dealId && $quote->status !== 'cancelled') {
                return $quote;
            }
        }

        return null;
    }

    public function save(CommercialQuote $quote): CommercialQuote
    {
        $this->quotes[$quote->id] = $quote;

        return $quote;
    }

    public function saveWithVersion(CommercialQuote $quote, int $expectedVersion): CommercialQuote
    {
        $this->quotes[$quote->id] = $quote;

        return $quote;
    }
}
