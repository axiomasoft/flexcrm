<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Modules\AiMetering\Infrastructure\ControLLM\FlexCrmControLlmAdapter;
use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\MultiSellerOrderSplitterService;
use FlexCrm\Modules\Billing\Domain\Events\SubledgerJournalReadyV1;
use FlexCrm\Modules\Billing\Domain\ValueObjects\BillingCycle;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteRequest;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\RuFiscal54FzAndEdoAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Outbox\SubledgerJournalWriter;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgPricingQuoteRepository;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use FlexCrm\Modules\Billing\Tests\Support\QuoteInvoiceFixture;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

require_once dirname(__DIR__).'/Support/QuoteInvoiceFixture.php';

/**
 * Live PostgreSQL 19 integration verification (`E6.5` §5 #3, `ADR-N22`, `ADR-N24`, `ADR-N33`, `S04`, `S05`, `S06`, `S08`):
 * - Positive 1: 15-min `lockQuote` -> atomic `consumeLockedQuote` -> `SubledgerJournalReadyV1` written to Outbox in same `Tx1` + `FORCE RLS` verified.
 * - Positive 2: B2B dunning overdue on mid-cycle addon rolls back ONLY that addon's revision in `trf_assignment_revisions`, leaving `plan:base` active.
 * - Negative 1: Re-consumption, 15-min expiration, wrong `quote_jcs_hash`, or changed `base_revision_id` -> `409 billing.pricing_quote_expired_or_stale`.
 * - Negative 2: Issuing `Возврат прихода` without `trf_grant_freezes` (`state = 'frozen'`) OR without sufficient unconsumed `ControLLM` balance -> `409 billing.refund_preconditions_unmet`.
 */
#[Group('pg-integration')]
final class QuoteLockConsumeBilliumDunningAndRefundTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?PostgresConnection $db = null;
    private string $dbName = 'flexcrm_test_e65';

    protected function setUp(): void
    {
        parent::setUp();

        [$dsn, $user, $password, $dbName] = $this->resolvePg19ConnectionConfig();
        $this->dbName = $dbName;

        $this->pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->db = new PostgresConnection($this->pdo, $this->dbName);

        // Keep DDL and data isolated, including policies created by the migrations.
        $this->db->beginTransaction();
        $this->bootstrapControlPlaneSchemas();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null && $this->db->transactionLevel() > 0) {
            $this->db->rollBack(0);
        }
        $this->pdo = null;
        $this->db = null;

        parent::tearDown();
    }

    public function testLockConsumeQuoteWritesSubledgerOutboxInSameTx1AndEnforcesForceRls(): void
    {
        self::assertNotNull($this->db);

        $accountId = UuidV7::generate();
        $catalogVersionId = $this->seedPublishedCatalogVersion();
        $baseRevisionId = UuidV7::generate();
        $lockedAt = new DateTimeImmutable('2026-12-03T12:00:00Z', new DateTimeZone('UTC'));

        $quoteRepo = new PgPricingQuoteRepository($this->db);
        $billiumAdapter = new PgInvoiceRepository($this->db);
        $journalWriter = new SubledgerJournalWriter($this->db);
        $controLlmAdapter = new FlexCrmControLlmAdapter($this->db);
        $controLlmService = new ControLlmMeteringService($controLlmAdapter, static fn (): DateTimeImmutable => $lockedAt);

        $calculator = new HamiltonTariffPriceCalculator(
            quotes: $quoteRepo,
            invoices: $billiumAdapter,
            clock: static fn (): DateTimeImmutable => $lockedAt,
        );

        $orchestrator = new BillingOrchestrationService(
            calculator: $calculator,
            splitter: new MultiSellerOrderSplitterService(),
            invoices: $billiumAdapter,
            recordSubledgerJournal: static function (SubledgerJournalReadyV1 $event) use ($journalWriter): void {
                $journalWriter->record($event);
            },
            aiCreditsPackGranter: static function (string $acc, int $qty, string $opId, string $invId) use ($controLlmService): void {
                $unused = $controLlmService->grantPackCredits($acc, $qty, $opId, $invId);
                unset($unused);
            },
        );

        $breakdown = $calculator->calculate(new TariffQuoteRequest(
            accountId: $accountId,
            catalogVersionId: $catalogVersionId,
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: $lockedAt,
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 10,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 79000]],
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
            baseRevisionId: $baseRevisionId,
            lockQuote: true,
        ));

        self::assertNotNull($breakdown->quoteId);
        self::assertSame('2026-12-03T12:15:00Z', $breakdown->expiresAt?->format('Y-m-d\TH:i:s\Z'));

        $operationId = 'op-settle-'.UuidV7::generate();
        $consumeNow = $lockedAt->modify('+5 minutes');

        $stored = $quoteRepo->findById($accountId, $breakdown->quoteId);
        self::assertNotNull($stored);
        $replayed = $calculator->calculate($stored['request_payload']);
        self::assertSame($breakdown->quoteJcsHash, $replayed->quoteJcsHash);
        self::assertSame($breakdown->toCanonicalPayload(), $replayed->toCanonicalPayload());
        $invoiceId = QuoteInvoiceFixture::draft($billiumAdapter, $breakdown);
        self::assertSame('pending', $billiumAdapter->findInvoice($accountId, $invoiceId)['status']);
        $changed = $stored['request_payload'];
        $changed['items'][0]['price_bands'][0]['unit_price_minor']++;
        $this->assertQuoteConflict(fn () => $orchestrator->checkoutAndSettleLockedQuote(
            $calculator->calculate($changed), $breakdown->quoteId, $breakdown->quoteJcsHash,
            $baseRevisionId, $operationId, $invoiceId, now: $consumeNow,
        ));

        try {
            $this->db->transaction(fn (): array => $orchestrator->checkoutAndSettleLockedQuote(
                $replayed, $breakdown->quoteId, $breakdown->quoteJcsHash, $baseRevisionId, $operationId, $invoiceId, $consumeNow,
            ));
            self::fail('Settlement must reject a pending invoice without a verified allocation.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.invoice_not_settleable', $problem->errorCode);
        }
        self::assertSame('locked', $quoteRepo->findById($accountId, $breakdown->quoteId)['status']);
        self::assertSame(0, $controLlmService->getBalance($accountId)['available_minor']);
        try {
            $unpaid = $controLlmService->grantPackCredits($accountId, 2, 'before-payment', $invoiceId);
            self::fail('Direct pack grant on an unpaid invoice was accepted.');
        } catch (DomainProblem $problem) {
            self::assertSame('ai_metering.pack_not_payable', $problem->errorCode);
        }
        QuoteInvoiceFixture::verified($this->db, $billiumAdapter, $accountId, $invoiceId);
        $result = $this->db->transaction(fn (): array => $orchestrator->checkoutAndSettleLockedQuote(
            breakdown: $replayed,
            quoteId: $breakdown->quoteId,
            expectedJcsHash: $breakdown->quoteJcsHash,
            currentBaseRevisionId: $baseRevisionId,
            operationId: $operationId,
            invoiceId: $invoiceId,
            now: $consumeNow,
        ));

        self::assertSame('consumed', $result['consumed_quote']['status']);
        self::assertSame('settled', $result['invoice']['status']);
        self::assertSame($invoiceId, $result['invoice']['id']);
        try {
            $duplicate = $controLlmService->grantPackCredits($accountId, 2, 'different-operation', $invoiceId);
            self::fail('Same invoice must not fund another pack grant.');
        } catch (DomainProblem $problem) {
            self::assertSame('ai_metering.pack_not_payable', $problem->errorCode);
        }
        self::assertSame(2000000, $controLlmService->getBalance($accountId)['available_minor']);

        // Verify SubledgerJournalReadyV1 durable outbox row with separated ratable vs upon_consumption lines
        /** @var stdClass|null $outboxRow */
        $outboxRow = $this->db->selectOne(
            <<<'SQL'
            SELECT event_type, ratable_lines_count, upon_consumption_lines_count, total_net_minor, total_vat_minor, total_gross_minor
              FROM billing.billium_subledger_outbox
             WHERE account_id = CAST(? AS uuid)
               AND operation_id = ?
            SQL,
            [$accountId, $operationId],
            false,
        );
        self::assertNotNull($outboxRow);
        self::assertSame(SubledgerJournalReadyV1::EVENT_NAME, $outboxRow->event_type);
        self::assertSame(1, (int) $outboxRow->ratable_lines_count);
        self::assertSame(1, (int) $outboxRow->upon_consumption_lines_count);
        self::assertSame(1290000, (int) $outboxRow->total_net_minor);
        self::assertSame(110000, (int) $outboxRow->total_vat_minor);
        self::assertSame(1400000, (int) $outboxRow->total_gross_minor);

        // Verify ENABLE + FORCE ROW LEVEL SECURITY on cp_pricing_quotes, billium_*, and ai_metering.*
        $rlsRows = $this->db->select(
            <<<'SQL'
            SELECT n.nspname, c.relname, c.relrowsecurity, c.relforcerowsecurity
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE (n.nspname = 'entitlements' AND c.relname = 'cp_pricing_quotes')
                OR (n.nspname = 'billing' AND c.relname IN ('billium_ar_invoices', 'billium_subledger_outbox'))
                OR (n.nspname = 'ai_metering' AND c.relname IN ('ai_credit_accounts', 'ai_credit_reservations', 'ai_usage_receipts'))
            SQL,
            [],
            false,
        );
        self::assertCount(6, $rlsRows);
        foreach ($rlsRows as $rlsRow) {
            self::assertTrue((bool) $rlsRow->relrowsecurity, "ENABLE RLS missing on {$rlsRow->nspname}.{$rlsRow->relname}");
            self::assertTrue((bool) $rlsRow->relforcerowsecurity, "FORCE RLS missing on {$rlsRow->nspname}.{$rlsRow->relname}");
        }
    }

    public function testStaleExpiredTamperedOrReconsumedQuoteThrows409Conflict(): void
    {
        self::assertNotNull($this->db);

        $accountId = UuidV7::generate();
        $catalogVersionId = $this->seedPublishedCatalogVersion();
        $rev1 = UuidV7::generate();
        $rev2 = UuidV7::generate();
        $lockedAt = new DateTimeImmutable('2026-12-03T14:00:00Z', new DateTimeZone('UTC'));

        $quoteRepo = new PgPricingQuoteRepository($this->db);
        $calculator = new HamiltonTariffPriceCalculator(
            quotes: $quoteRepo,
            clock: static fn (): DateTimeImmutable => $lockedAt,
        );

        $request = new TariffQuoteRequest(
            accountId: $accountId,
            catalogVersionId: $catalogVersionId,
            billingCycle: BillingCycle::Monthly,
            sellerTaxRegime: TaxRegime::Vat22,
            effectiveAt: $lockedAt,
            items: [
                [
                    'slot_key' => 'plan:base',
                    'quantity' => 5,
                    'tier_mode' => 'flat_unit',
                    'price_bands' => [['min_qty' => 1, 'max_qty' => null, 'unit_price_minor' => 79000]],
                    'tax_category' => TaxRegime::CATEGORY_STANDARD_SERVICE,
                ],
            ],
            baseRevisionId: $rev1,
            lockQuote: true,
        );

        $quoteA = $calculator->calculate($request);
        self::assertNotNull($quoteA->quoteId);

        // 1. Wrong quote_jcs_hash -> 409 billing.pricing_quote_expired_or_stale
        $this->assertQuoteConflict(fn (): array => $calculator->consumeLockedQuote(
            accountId: $accountId,
            quoteId: $quoteA->quoteId,
            expectedJcsHash: str_repeat('f', 64),
            currentBaseRevisionId: $rev1,
            now: $lockedAt->modify('+1 minute'),
        ));

        // 2. Changed base_revision_id -> 409 billing.pricing_quote_expired_or_stale
        $this->assertQuoteConflict(fn (): array => $calculator->consumeLockedQuote(
            accountId: $accountId,
            quoteId: $quoteA->quoteId,
            expectedJcsHash: $quoteA->quoteJcsHash,
            currentBaseRevisionId: $rev2,
            now: $lockedAt->modify('+1 minute'),
        ));

        // 3. Expired (> 15 minutes) -> 409 billing.pricing_quote_expired_or_stale
        $this->assertQuoteConflict(fn (): array => $calculator->consumeLockedQuote(
            accountId: $accountId,
            quoteId: $quoteA->quoteId,
            expectedJcsHash: $quoteA->quoteJcsHash,
            currentBaseRevisionId: $rev1,
            now: $lockedAt->modify('+15 minutes +1 second'),
        ));

        // 4. First valid consumption within 15m succeeds, second consumption -> 409 billing.pricing_quote_expired_or_stale
        $consumed = $calculator->consumeLockedQuote(
            accountId: $accountId,
            quoteId: $quoteA->quoteId,
            expectedJcsHash: $quoteA->quoteJcsHash,
            currentBaseRevisionId: $rev1,
            now: $lockedAt->modify('+2 minutes'),
        );
        self::assertSame('consumed', $consumed['status']);

        $this->assertQuoteConflict(fn (): array => $calculator->consumeLockedQuote(
            accountId: $accountId,
            quoteId: $quoteA->quoteId,
            expectedJcsHash: $quoteA->quoteJcsHash,
            currentBaseRevisionId: $rev1,
            now: $lockedAt->modify('+3 minutes'),
        ));
    }

    public function testOverdueMidCycleAddonDunningRollsBackOnlyAddonRevisionLeavingBaseActive(): void
    {
        self::assertNotNull($this->db);

        $accountId = UuidV7::generate();
        [$baseRevId, $addonRevId] = $this->seedTarifflerBaseAndMidCycleAddonRevisions($accountId);

        $billiumAdapter = new PgInvoiceRepository($this->db);
        $orchestrator = new BillingOrchestrationService(
            calculator: new HamiltonTariffPriceCalculator(),
            splitter: new MultiSellerOrderSplitterService(),
            invoices: $billiumAdapter,
            addonDunningRollback: static fn (string $acc, string $slot, string $revId): bool => $billiumAdapter->rollbackOverdueAddonRevision($acc, $slot, $revId),
        );

        $addonInvoiceId = UuidV7::generate();
        $billiumAdapter->createInvoice([
            'id' => $addonInvoiceId,
            'account_id' => $accountId,
            'slot_key' => 'app:construction',
            'assignment_revision_id' => $addonRevId,
            'status' => 'unpaid',
            'buyer_kind' => 'b2b',
            'payment_method' => 'bank_wire',
            'total_net_minor' => 500000,
            'total_vat_minor' => 110000,
            'total_gross_minor' => 610000,
            'lines_json' => [],
        ]);

        $dunningOutcome = $orchestrator->handleOverdueMidCycleAddonInvoice(
            accountId: $accountId,
            invoiceId: $addonInvoiceId,
            addonSlotKey: 'app:construction',
            addonRevisionId: $addonRevId,
            overdueAt: new DateTimeImmutable('2026-12-20T00:00:00Z', new DateTimeZone('UTC')),
        );

        self::assertTrue($dunningOutcome['rolled_back']);
        self::assertSame('overdue', $dunningOutcome['invoice']['status']);

        /** @var stdClass|null $baseRow */
        $baseRow = $this->db->selectOne(
            'SELECT closed_by_revision FROM entitlements.trf_assignment_revisions WHERE id = CAST(? AS uuid)',
            [$baseRevId],
            false,
        );
        /** @var stdClass|null $addonRow */
        $addonRow = $this->db->selectOne(
            'SELECT closed_by_revision FROM entitlements.trf_assignment_revisions WHERE id = CAST(? AS uuid)',
            [$addonRevId],
            false,
        );

        self::assertNotNull($baseRow);
        self::assertNotNull($addonRow);
        self::assertNull($baseRow->closed_by_revision, 'plan:base revision must remain active and open');
        self::assertSame(2, (int) $addonRow->closed_by_revision, 'Overdue mid-cycle addon revision must be closed');
    }

    public function testRefundNeedsExplicitConfirmationForTheSameCommand(): void
    {
        self::assertNotNull($this->db);
        $account = UuidV7::generate();
        $invoice = UuidV7::generate();
        $grant = UuidV7::generate();
        $command = UuidV7::generate();
        $confirmed = [
            'account_id' => $account,
            'invoice_id' => $invoice,
            'refund_command_id' => $command,
            'refund_gross_minor' => 305000,
            'receipt_stage' => 'refund',
            'edo_document' => 'ukd_502',
            'status' => 'issued',
        ];
        $orchestrator = fn (?\Closure $issuer): BillingOrchestrationService => new BillingOrchestrationService(
            calculator: new HamiltonTariffPriceCalculator(),
            splitter: new MultiSellerOrderSplitterService(),
            invoices: new PgInvoiceRepository($this->db),
            tarifflerFreezeVerifier: static fn (): bool => true,
            fiscalRefundIssuer: $issuer,
        );

        foreach ([
            null,
            static fn (): null => null,
            static fn (): array => [],
            static fn (): array => ['account_id' => UuidV7::generate()] + $confirmed,
            static fn (): array => ['invoice_id' => UuidV7::generate()] + $confirmed,
            static fn (): array => ['refund_command_id' => UuidV7::generate()] + $confirmed,
            static fn (): array => ['refund_gross_minor' => 1] + $confirmed,
            static fn (): array => ['status' => 'pending'] + $confirmed,
        ] as $issuer) {
            try {
                $unexpected = $orchestrator($issuer)->issueRefundWithFreeze($account, $invoice, $grant, $command, 305000);
                self::fail('Unconfirmed refund was accepted.');
            } catch (DomainProblem $problem) {
                self::assertSame($issuer === null ? 'billing.refund_issuer_unavailable' : 'billing.refund_unconfirmed', $problem->errorCode);
                self::assertSame($issuer === null, $problem->isRetryable());
            }
        }

        try {
            $unexpected = $orchestrator(null)->issueRefundWithFreeze($account, $invoice, $grant, ' ', 305000);
            self::fail('Blank refund command passed validation.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.invalid_refund', $problem->errorCode);
        }

        $issuer = static function (string $invoiceId, int $amount, string $commandId, string $accountId) use ($confirmed, $account): array {
            self::assertSame($account, $accountId);
            self::assertSame($confirmed['invoice_id'], $invoiceId);
            self::assertSame($confirmed['refund_gross_minor'], $amount);
            self::assertSame($confirmed['refund_command_id'], $commandId);

            return $confirmed;
        };
        self::assertSame($confirmed, $orchestrator($issuer)->issueRefundWithFreeze($account, $invoice, $grant, $command, 305000));
    }

    public function testRefundReceiptEnforcesTarifflerGrantFreezeAndControLlmUnconsumedBalance(): void
    {
        self::assertNotNull($this->db);

        $accountId = UuidV7::generate();
        $invoiceId = UuidV7::generate();
        $refundCommandId = UuidV7::generate();
        [$spaceId, $poolId, $grantId] = $this->seedTarifflerFiniteGrant($accountId, 1_000_000);

        $billiumAdapter = new PgInvoiceRepository($this->db);
        $controLlmAdapter = new FlexCrmControLlmAdapter($this->db);
        $controLlmService = new ControLlmMeteringService($controLlmAdapter);
        $fiscalAdapter = new RuFiscal54FzAndEdoAdapter(
            connection: $this->db,
            grantFreezeCheck: static fn (string $acc, string $gId, string $cmdId): bool => $billiumAdapter->hasActiveGrantFreeze($acc, $gId, $cmdId),
            controLlmBalanceCheck: static fn (string $acc, int $credits): bool => $controLlmService->verifyUnconsumedBalanceForRefund($acc, $credits),
        );

        $billiumAdapter->createInvoice([
            'id' => $invoiceId,
            'account_id' => $accountId,
            'status' => 'pending',
            'buyer_kind' => 'b2c',
            'payment_method' => 'card',
            'total_net_minor' => 250000,
            'total_vat_minor' => 55000,
            'total_gross_minor' => 305000,
            'lines_json' => [[
                'slot_key' => 'pack:ai_credits_1m', 'quantity' => 1,
                'revenue_recognition' => 'upon_consumption', 'gross_minor' => 305000,
            ]],
        ]);
        QuoteInvoiceFixture::verified($this->db, $billiumAdapter, $accountId, $invoiceId);
        $billiumAdapter->markSettled($accountId, $invoiceId, new DateTimeImmutable());

        $unusedGrant = $controLlmService->grantPackCredits($accountId, 1, 'op-grant-1', $invoiceId);
        unset($unusedGrant);

        try {
            $unexpected = $fiscalAdapter->issueRefundReceiptWithPreconditions(
                $accountId, $invoiceId, $grantId, '', 250000, 55000, 305000,
            );
            self::fail('Empty command ID reached the fiscal adapter.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.invalid_refund', $problem->errorCode);
        }

        // Negative 2A: Attempting KKT refund BEFORE freezing grant in trf_grant_freezes -> 409 billing.refund_preconditions_unmet
        try {
            $unused = $fiscalAdapter->issueRefundReceiptWithPreconditions(
                accountId: $accountId,
                invoiceId: $invoiceId,
                grantId: $grantId,
                refundCommandId: $refundCommandId,
                refundNetMinor: 250000,
                refundVatMinor: 55000,
                refundGrossMinor: 305000,
                refundAiCreditsMinor: 1_000_000,
            );
            unset($unused);
            self::fail('Expected 409 billing.refund_preconditions_unmet when trf_grant_freezes is missing.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.refund_preconditions_unmet', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Freeze the grant in entitlements.trf_grant_freezes
        $this->insertGrantFreeze($spaceId, $accountId, $poolId, $grantId, $refundCommandId, 1_000_000);

        // Consume 300,000 AI credits so unconsumed balance drops to 700,000 (< 1,000,000)
        $res = $controLlmService->reserve($accountId, 'op-res-consume', 'gemini-4-carbon', 300_000);
        // Negative 2B: Attempting full pack refund when ControLLM unconsumed balance is insufficient -> 409 billing.refund_preconditions_unmet
        try {
            $unused = $fiscalAdapter->issueRefundReceiptWithPreconditions(
                accountId: $accountId,
                invoiceId: $invoiceId,
                grantId: $grantId,
                refundCommandId: $refundCommandId,
                refundNetMinor: 250000,
                refundVatMinor: 55000,
                refundGrossMinor: 305000,
                refundAiCreditsMinor: 1_000_000,
            );
            unset($unused);
            self::fail('Expected 409 billing.refund_preconditions_unmet when ControLLM balance is below refunded pack.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.refund_preconditions_unmet', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Release reservation -> unconsumed balance restored to 1,000,000 -> refund succeeds!
        $unusedRel = $controLlmService->release($accountId, $res['id'], 'op-res-release');
        unset($unusedRel);

        $issued = $fiscalAdapter->issueRefundReceiptWithPreconditions(
            accountId: $accountId,
            invoiceId: $invoiceId,
            grantId: $grantId,
            refundCommandId: $refundCommandId,
            refundNetMinor: 250000,
            refundVatMinor: 55000,
            refundGrossMinor: 305000,
            refundAiCreditsMinor: 1_000_000,
        );

        self::assertSame(2, $issued['kkt_refund_receipt'][1054]);
        self::assertSame('ukd_502', $issued['edo_ukd_502']['document_kind']);
        self::assertSame('29@', $issued['edo_ukd_502']['order_code']);

        $replay = $fiscalAdapter->issueRefundReceiptWithPreconditions(
            $accountId, $invoiceId, $grantId, $refundCommandId, 250000, 55000, 305000, 1_000_000,
            new DateTimeImmutable('+1 hour'),
        );
        self::assertSame($issued['document_id'], $replay['document_id']);
        self::assertEquals($issued, $replay);
        try {
            $unexpected = $fiscalAdapter->issueRefundReceiptWithPreconditions(
                $accountId, $invoiceId, $grantId, $refundCommandId, 250001, 55000, 305001, 1_000_000,
            );
            self::fail('Refund command cannot be reused with a different amount.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.refund_command_conflict', $problem->errorCode);
        }
        self::assertSame(1, (int) $this->db->scalar(
            "SELECT count(*) FROM billing.cp_fiscal_edo_documents WHERE account_id = ? AND kkt_receipt_json->>'refund_command_id' = ?",
            [$accountId, $refundCommandId],
        ));
    }

    /**
     * @param callable(): mixed $callback
     */
    private function assertQuoteConflict(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected DomainProblem(billing.pricing_quote_expired_or_stale) was not thrown.');
        } catch (DomainProblem $problem) {
            self::assertSame('billing.pricing_quote_expired_or_stale', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function resolvePg19ConnectionConfig(): array
    {
        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        if (is_string($dsn) && $dsn !== '') {
            return [
                $dsn,
                getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres',
                getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '',
                getenv('FLEXCRM_PG19_TEST_DB') ?: 'flexcrm_test_e65',
            ];
        }

        $host = getenv('FLEXCRM_DB_CONTROL_HOST') ?: getenv('TEST_PGHOST') ?: '';
        $port = getenv('FLEXCRM_DB_CONTROL_PORT') ?: getenv('TEST_PGPORT') ?: '5432';
        $db = getenv('FLEXCRM_DB_CONTROL_DATABASE') ?: getenv('TEST_PGMAINTENANCE_DB') ?: '';
        $user = getenv('TEST_PGUSERNAME') ?: 'postgres';
        $pass = getenv('FLEXCRM_DB_CONTROL_PASSWORD') ?: getenv('TEST_PGPASSWORD') ?: '';

        if ($host !== '' && $db !== '') {
            return ["pgsql:host={$host};port={$port};dbname={$db}", $user, $pass, $db];
        }

        self::fail('Live PG 19 integration DSN (FLEXCRM_PG19_TEST_DSN or FLEXCRM_DB_CONTROL_HOST) is not configured.');
    }

    private function bootstrapControlPlaneSchemas(): void
    {
        self::assertNotNull($this->pdo);
        self::assertNotNull($this->db);

        $this->pdo->exec(<<<'SQL'
            DO $$
            DECLARE
                r text;
            BEGIN
                FOREACH r IN ARRAY ARRAY[
                    'cp_owner', 'cp_migrator', 'cp_runtime', 'cp_worker', 'cp_maintenance',
                    'flexcrm_archiver', 'flexcrm_replicator'
                ] LOOP
                    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = r) THEN
                        EXECUTE pg_catalog.format('CREATE ROLE %I NOLOGIN NOBYPASSRLS', r);
                    END IF;
                END LOOP;
            END $$;
            CREATE SCHEMA IF NOT EXISTS ext;
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
            CREATE SCHEMA IF NOT EXISTS entitlements;
            CREATE SCHEMA IF NOT EXISTS billing;
            CREATE SCHEMA IF NOT EXISTS ai_metering;
            SET search_path = entitlements, billing, ai_metering, ext, pg_temp;
            SQL);

        $root = dirname(__DIR__, 5);
        $sqlDir = $root.'/modules/central/Entitlements/src/Infrastructure/Database/Sql';

        if ($this->db->scalar("SELECT pg_catalog.to_regclass('entitlements.trf_spaces') IS NULL") === true) {
            foreach (['catalog.php', 'funding.php'] as $sqlFile) {
                $ddl = require $sqlDir.'/'.$sqlFile;
                $this->pdo->exec('SET search_path = entitlements, ext, pg_temp; '.$ddl);
            }
        }

        if ($this->db->scalar("SELECT pg_catalog.to_regclass('entitlements.trf_grant_freezes') IS NULL") === true) {
            $this->pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS entitlements.trf_grant_freezes (
                    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                    space_id uuid NOT NULL REFERENCES entitlements.trf_spaces (id),
                    account_id uuid NOT NULL,
                    grant_id uuid NOT NULL,
                    refund_command_id uuid NOT NULL,
                    pool_id uuid NOT NULL,
                    effective_grant_id uuid NOT NULL,
                    operation_key text NOT NULL CHECK (operation_key <> ''),
                    amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0),
                    state text NOT NULL CHECK (state IN ('frozen', 'committed', 'released')),
                    reason text NOT NULL CHECK (reason <> ''),
                    evidence_ref jsonb NOT NULL,
                    source_ref jsonb NOT NULL,
                    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                    resolved_at timestamptz NULL
                );
                SQL);
        }

        $migE64 = require $root.'/apps/central/database/migrations/2026_12_01_000604_create_entitlements_catalog_v2_and_seat_pools.php';
        $migE65 = require $root.'/apps/central/database/migrations/2026_12_01_000605_create_pricing_quotes_billing_rls_and_ai_metering.php';

        $migE64->upControlPlane($this->db);
        $migE65->upControlPlane($this->db);
        $payments = require $root.'/apps/central/database/migrations/2027_01_02_000001_bind_billium_invoice_settlement.php';
        $payments->upControlPlane($this->db);
    }

    private function seedPublishedCatalogVersion(): string
    {
        self::assertNotNull($this->db);

        /** @var stdClass|null $existing */
        $existing = $this->db->selectOne(
            "SELECT id FROM entitlements.cp_catalog_versions WHERE status = 'published' LIMIT 1",
            [],
            false,
        );
        if ($existing !== null) {
            return (string) $existing->id;
        }

        $id = UuidV7::generate();
        $sha = hash('sha256', $id);
        $verNum = random_int(1000, 999999);
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.cp_catalog_versions (id, version_number, schema_version, manifest_sha256, status, published_at)
            VALUES (CAST(? AS uuid), ?, '2.0', ?, 'published', pg_catalog.clock_timestamp())
            SQL,
            [$id, $verNum, $sha],
        );

        return $id;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function seedTarifflerBaseAndMidCycleAddonRevisions(string $accountId): array
    {
        self::assertNotNull($this->db);

        $spaceId = UuidV7::generate();
        $planId = UuidV7::generate();
        $planVersionId = UuidV7::generate();
        $baseAssignId = UuidV7::generate();
        $addonAssignId = UuidV7::generate();
        $baseRevId = UuidV7::generate();
        $addonRevId = UuidV7::generate();

        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_spaces (id, seller_namespace, seller_type, seller_external_id, environment, namespace, space_key)
            VALUES (CAST(? AS uuid), 'flexcrm', 'seller', 'flexcrm', 'live', 'saas', ?)
            SQL,
            [$spaceId, 'space-'.$spaceId],
        );
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_plans (space_id, id, plan_key, family_key, title)
            VALUES (CAST(? AS uuid), CAST(? AS uuid), 'standard', 'core', 'Standard')
            SQL,
            [$spaceId, $planId],
        );
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_plan_versions (space_id, id, plan_id, version, state, draft_token, terms_digest, published_at, published_by)
            VALUES (
                CAST(? AS uuid),
                CAST(? AS uuid),
                CAST(? AS uuid),
                1,
                'published',
                CAST(? AS uuid),
                ?,
                pg_catalog.clock_timestamp(),
                '{"actor":"system"}'::jsonb
            )
            SQL,
            [$spaceId, $planVersionId, $planId, UuidV7::generate(), str_repeat('b', 64)],
        );

        foreach ([[$baseAssignId, 'base-'.$accountId], [$addonAssignId, 'addon-'.$accountId]] as [$aId, $aKey]) {
            $this->db->statement(
                'INSERT INTO entitlements.trf_assignments (space_id, id, assignment_key) VALUES (CAST(? AS uuid), CAST(? AS uuid), ?)',
                [$spaceId, $aId, $aKey],
            );
        }

        $subjectJson = json_encode(['namespace' => 'flexcrm', 'type' => 'account', 'external_id' => $accountId], JSON_THROW_ON_ERROR);

        foreach ([
            [$baseRevId, $baseAssignId, 'plan:base'],
            [$addonRevId, $addonAssignId, 'app:construction'],
        ] as [$revId, $assignId, $slot]) {
            $this->db->statement(
                <<<'SQL'
                INSERT INTO entitlements.trf_assignment_revisions (
                    space_id, id, assignment_id, revision, segment, subject_ref, slot, plan_version_id,
                    funding_mode, valid, known, recorded_at, evidence_ref
                ) VALUES (
                    CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), 1, 1, CAST(? AS jsonb), ?, CAST(? AS uuid),
                    'none', '[2026-12-01T00:00:00Z,2027-01-01T00:00:00Z)'::tstzrange, '[1,)'::int8range,
                    pg_catalog.clock_timestamp(), '{"source":"test"}'::jsonb
                )
                SQL,
                [$spaceId, $revId, $assignId, $subjectJson, $slot, $planVersionId],
            );
        }

        return [$baseRevId, $addonRevId];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function seedTarifflerFiniteGrant(string $accountId, int $grantedMinor): array
    {
        self::assertNotNull($this->db);

        $spaceId = UuidV7::generate();
        $meterId = UuidV7::generate();
        $poolId = UuidV7::generate();
        $grantId = UuidV7::generate();

        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_spaces (id, seller_namespace, seller_type, seller_external_id, environment, namespace, space_key)
            VALUES (CAST(? AS uuid), 'flexcrm', 'seller', 'flexcrm', 'live', 'saas', ?)
            SQL,
            [$spaceId, 'space-'.$spaceId],
        );
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_meters (space_id, id, meter_key, version, unit, scale, aggregation, dimension_schema, handler_id, handler_version, digest)
            VALUES (CAST(? AS uuid), CAST(? AS uuid), 'ai_credits', '1.0', 'credit', 0, 'additive', '{}'::jsonb, 'ai_credits', '1.0', ?)
            SQL,
            [$spaceId, $meterId, str_repeat('c', 64)],
        );
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_pools (space_id, id, pool_key, owner_ref, meter_id, mode, calendar_ref, calendar_version, calendar_rules)
            VALUES (CAST(? AS uuid), CAST(? AS uuid), ?, '{"type":"account"}'::jsonb, CAST(? AS uuid), 'finite_grants', '{}'::jsonb, '1', '{}'::jsonb)
            SQL,
            [$spaceId, $poolId, 'pool-'.$poolId, $meterId],
        );
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_pool_balances (space_id, pool_id, meter_id, mode, granted)
            VALUES (CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), 'finite_grants', ?)
            SQL,
            [$spaceId, $poolId, $meterId, $grantedMinor],
        );

        $beneficiaryJson = json_encode(['namespace' => 'flexcrm', 'type' => 'account', 'external_id' => $accountId], JSON_THROW_ON_ERROR);
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_grants (
                space_id, id, pool_id, occurrence_key, beneficiary_ref, agreement_revision,
                initial_minor, granted, priority, starts_at, created_at, funding_evidence
            ) VALUES (
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, CAST(? AS jsonb), 'rev-1',
                ?, ?, 100, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp(), '{}'::jsonb
            )
            SQL,
            [$spaceId, $grantId, $poolId, 'occ-'.$grantId, $beneficiaryJson, $grantedMinor, $grantedMinor],
        );

        return [$spaceId, $poolId, $grantId];
    }

    private function insertGrantFreeze(
        string $spaceId,
        string $accountId,
        string $poolId,
        string $grantId,
        string $refundCommandId,
        int $amountMinor,
    ): void {
        self::assertNotNull($this->db);

        $sourceJson = json_encode(['namespace' => 'flexcrm', 'type' => 'billing', 'external_id' => $accountId], JSON_THROW_ON_ERROR);
        $this->db->statement(
            <<<'SQL'
            INSERT INTO entitlements.trf_grant_freezes (
                id, space_id, account_id, grant_id, refund_command_id, pool_id, effective_grant_id,
                operation_key, amount_minor, state, reason, evidence_ref, source_ref
            ) VALUES (
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid),
                ?, ?, 'frozen', 'customer_refund', '{}'::jsonb, CAST(? AS jsonb)
            )
            SQL,
            [UuidV7::generate(), $spaceId, $accountId, $grantId, $refundCommandId, $poolId, $grantId, $refundCommandId, $amountMinor, $sourceJson],
        );
    }
}
