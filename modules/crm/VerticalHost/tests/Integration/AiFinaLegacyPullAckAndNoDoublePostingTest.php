<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\RationalVatRate;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceFinanceDocumentBridge;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaControlTotalsJob;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaOutboxDispatcher;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaReconciliationConsumer;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\LegacyAiFinaExportFacade;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgExternalEntityLinkRepository;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

$repoRoot = dirname(__DIR__, 5);
if (is_file($repoRoot.'/packages/testing/tests/bootstrap.php')) {
    require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
}
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Money/ZeroFloatAssertion.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Json/JcsDigest.php',
    '/packages/kernel/src/Events/EventEnvelope.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/kernel/src/Database/RlsPolicyBuilder.php',
    '/packages/kernel/src/Database/FlexTenantMigration.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Entity/EntityTypeKey.php',
    '/packages/sdk/src/Entity/EntityRef.php',
    '/packages/sdk/src/Events/Finance/VatRateCode.php',
    '/packages/sdk/src/Events/Finance/FinanceDocumentKind.php',
    '/packages/sdk/src/Events/Finance/FinanceDocumentLineV1.php',
    '/packages/sdk/src/Events/Finance/FinanceDocumentReadyV1.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/RationalVatRate.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/MoneyLineTotals.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialInvoice.php',
    '/modules/crm/Commerce/src/Domain/Entities/QuoteLineItem.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/CommerceFinanceDocumentBridge.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/ExternalEntityLink.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/ExternalEntityLinkRepository.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Persistence/PgExternalEntityLinkRepository.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/ProxymaSiblingGateway.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaExportBatch.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaCursorAckResult.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaExportPort.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/LegacyAiFinaExportFacade.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaOutboxDispatcher.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaReconciliationConsumer.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaControlTotalsJob.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class AiFinaLegacyPullAckAndNoDoublePostingTest extends TestCase
{
    private const string ACCOUNT_ID = '01960000-0000-7000-8000-000000000042';
    private const string COMPANY_ID = '01960000-0000-7000-8000-000000000201';
    private const string COUNTERPARTY_ID = '01960000-0000-7000-8000-000000000299';
    private const string KS2_ID = '01960000-0000-7000-8000-000000000601';

    #[Test]
    public function concurrentPushAndLegacyPullYieldSinglePostingAndZeroDrift(): void
    {
        // 1. Verify integration-aifina migration DDL, 4x4 InitPlan FORCE RLS, 0 cross-schema FK, 0 floats
        $repoRoot = dirname(__DIR__, 5);
        $migration = require $repoRoot.'/apps/crm/database/migrations/integration/2026_09_04_000100_create_integration_aifina_tables_and_rls.php';
        $ddlRecorder = new IntegrationDdlRecordingConnection();
        $upMethod = new ReflectionMethod($migration, 'upTenant');
        $upMethod->invoke($migration, $ddlRecorder, new RlsPolicyBuilder($ddlRecorder, 'integration'));
        $ddl = implode("\n", $ddlRecorder->statements);

        foreach ([
            'aifina_entity_links',
            'aifina_sync_intents',
            'aifina_export_cursors',
            'aifina_reconciliation_runs',
        ] as $tbl) {
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS integration.'.$tbl, $ddl);
            self::assertStringContainsString('ALTER TABLE integration.'.$tbl.' ENABLE ROW LEVEL SECURITY', $ddl);
            self::assertStringContainsString('ALTER TABLE integration.'.$tbl.' FORCE ROW LEVEL SECURITY', $ddl);
            self::assertStringContainsString('p_int_'.$tbl.'_sel', $ddl);
            self::assertStringContainsString('p_int_'.$tbl.'_ins', $ddl);
            self::assertStringContainsString('p_int_'.$tbl.'_upd', $ddl);
            self::assertStringContainsString('p_int_'.$tbl.'_del', $ddl);
        }
        self::assertStringNotContainsString('REFERENCES ', $ddl, 'Zero cross-schema foreign keys allowed.');
        self::assertDoesNotMatchRegularExpression('/\b(float4|float8|double\s+precision|real)\b/i', $ddl);

        // 2. Stand up in-memory integration DB + simulated separate-DB iFina ledger deduplicating by operation_id
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryIntegrationConnection();
        $linkRepo = new PgExternalEntityLinkRepository($conn);

        /** @var array<string, array{journal_entry_id: string, invoice_entity_id: string, net_minor: int, vat_minor: int, gross_minor: int, doc_number: string}> $iFinaLedgerByOperationId */
        $iFinaLedgerByOperationId = [];

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$iFinaLedgerByOperationId): array {
                $path = (string) ($req['path'] ?? '');
                if ($path === '/federated/v1/documents/sync') {
                    $opId = (string) ($req['headers']['FlexCrm-Operation-Id'] ?? '');
                    /** @var array<string, mixed> $body */
                    $body = json_decode((string) $req['body'], true, 32, JSON_THROW_ON_ERROR);
                    if (! isset($iFinaLedgerByOperationId[$opId])) {
                        $iFinaLedgerByOperationId[$opId] = [
                            'journal_entry_id' => UuidV7::generate(),
                            'invoice_entity_id' => UuidV7::generate(),
                            'net_minor' => (int) $body['total_net_minor'],
                            'vat_minor' => (int) $body['total_vat_minor'],
                            'gross_minor' => (int) $body['total_gross_minor'],
                            'doc_number' => (string) $body['document_number'],
                        ];
                    }

                    return [
                        'status' => 200,
                        'body' => $iFinaLedgerByOperationId[$opId],
                    ];
                }

                if (str_starts_with($path, '/federated/v1/control-totals')) {
                    $net = 0;
                    $vat = 0;
                    $gross = 0;
                    foreach ($iFinaLedgerByOperationId as $row) {
                        $net += $row['net_minor'];
                        $vat += $row['vat_minor'];
                        $gross += $row['gross_minor'];
                    }

                    return [
                        'status' => 200,
                        'body' => [
                            'operation_count' => count($iFinaLedgerByOperationId),
                            'net_minor' => $net,
                            'vat_minor' => $vat,
                            'gross_minor' => $gross,
                            'operation_ids' => array_keys($iFinaLedgerByOperationId),
                        ],
                    ];
                }

                return ['status' => 200, 'body' => []];
            },
            webhookSigningSecret: 'whsec_test_secret_32b',
            db: $conn,
        );

        $dispatcher = new AiFinaOutboxDispatcher(
            db: $conn,
            gateway: $gateway,
            entityLinks: $linkRepo,
            clock: static fn (): DateTimeImmutable => $now,
        );
        $legacyPort = new LegacyAiFinaExportFacade(
            db: $conn,
            clock: static fn (): DateTimeImmutable => $now,
        );

        // 3. Record KS-2 act (Account 62.01) AND Commerce invoice via CommerceFinanceDocumentBridge
        $ks2Doc = $this->makeKs2FinanceDocument('01960000-0000-7000-8000-000000000701');
        $ks2IntentFirst = $dispatcher->recordFinanceDocumentReady($ks2Doc);
        // Duplicate ingest of same KS-2 must be idempotent on (account_id, company_id, idempotency_key)
        $ks2IntentDup = $dispatcher->recordFinanceDocumentReady($ks2Doc);
        self::assertSame($ks2IntentFirst['operation_id'], $ks2IntentDup['operation_id']);
        self::assertSame($ks2IntentFirst['cursor_seq'], $ks2IntentDup['cursor_seq']);

        $commerceBridge = new CommerceFinanceDocumentBridge();
        $vat22 = new RationalVatRate(22, 100, 'vat_22');
        $lineTotals = $vat22->computeLineTotals(500000, 'RUB');
        $invoice = new CommercialInvoice(
            id: '01960000-0000-7000-8000-000000000602',
            companyId: self::COMPANY_ID,
            orderId: '01960000-0000-7000-8000-000000000603',
            invoiceNumber: 'INV-COMM-2026-01',
            status: 'issued',
            shipmentTaxDate: '2026-12-04',
            currency: 'RUB',
            totals: $lineTotals,
        );
        $quoteLine = new QuoteLineItem(
            id: '01960000-0000-7000-8000-000000000604',
            companyId: self::COMPANY_ID,
            quoteId: '01960000-0000-7000-8000-000000000605',
            lineNo: 1,
            productRef: 'SKU-LIC-01',
            title: 'Лицензия ПО',
            sku: 'SKU-LIC-01',
            qtyFixed6: '1.000000',
            unitMinor: 500000,
            vatRate: $vat22,
            totals: $lineTotals,
        );
        $commFinanceDoc = $commerceBridge->mapInvoiceToFinanceDocument(
            accountId: self::ACCOUNT_ID,
            invoice: $invoice,
            items: [$quoteLine],
            counterpartyCompanyId: self::COUNTERPARTY_ID,
            counterpartyInn: '7707083893',
            operationId: '01960000-0000-7000-8000-000000000702',
        );
        $_commIntent = $dispatcher->recordFinanceDocumentReady($commFinanceDoc);

        // 4. N-1 Legacy Pull BEFORE push finishes + Push Dispatch concurrently on the SAME rows!
        $pulledBatch = $legacyPort->pullAccount62Batch(self::ACCOUNT_ID, self::COMPANY_ID, null, 50);
        self::assertCount(2, $pulledBatch->items);
        self::assertSame('01960000-0000-7000-8000-000000000701', $pulledBatch->items[0]['operation_id']);

        // Simulate N-1 caller delivering pulled batch to iFina (deduplicated by operation_id)
        foreach ($pulledBatch->items as $pulledItem) {
            $opId = (string) $pulledItem['operation_id'];
            $iFinaLedgerByOperationId[$opId] = [
                'journal_entry_id' => UuidV7::generate(),
                'invoice_entity_id' => UuidV7::generate(),
                'net_minor' => (int) $pulledItem['total_net_minor'],
                'vat_minor' => (int) $pulledItem['total_vat_minor'],
                'gross_minor' => (int) $pulledItem['total_gross_minor'],
                'doc_number' => (string) ($pulledItem['payload']['document_number'] ?? 'DOC'),
            ];
        }

        // Push dispatcher runs concurrently over the same 2 intents -> deduplicates by operation_id!
        $dispatched = $dispatcher->dispatchBatch(
            accountId: self::ACCOUNT_ID,
            limit: 10,
            deadlineMonotonicNs: 20_000_000_000,
            nowMonotonicNs: 10_000_000_000,
        );
        self::assertCount(2, $dispatched);

        // Acknowledge N-1 cursor (idempotent even after push already marked rows posted_confirmed!)
        $ackResult = $legacyPort->ackAccount62Cursor(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            upToCursorSeq: $pulledBatch->nextCursorSeq,
            ackOperationId: UuidV7::generate(),
            batchReceiptSha256: $pulledBatch->batchReceiptSha256,
        );
        self::assertSame(2, $ackResult->ackedCursorSeq);
        self::assertFalse($ackResult->idempotentReplay);

        // Replay of the same ack is idempotent and pull after ack returns 0 new items
        $replayAck = $legacyPort->ackAccount62Cursor(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            upToCursorSeq: $pulledBatch->nextCursorSeq,
            ackOperationId: UuidV7::generate(),
            batchReceiptSha256: $pulledBatch->batchReceiptSha256,
        );
        self::assertTrue($replayAck->idempotentReplay);
        self::assertSame([], $legacyPort->pullAccount62Batch(self::ACCOUNT_ID, self::COMPANY_ID)->items);

        // Exactly 2 unique postings in iFina (1 for KS-2, 1 for Commerce invoice — 0 duplicates!)
        self::assertCount(2, $iFinaLedgerByOperationId);

        // 5. Inbound payment reconciliation triggers Sales automation (`payment_received`)
        /** @var list<array<string, mixed>> $automationEvents */
        $automationEvents = [];
        $webhookSecret = 'whsec_inbound_aifina_secret_32b';
        $consumer = new AiFinaReconciliationConsumer(
            db: $conn,
            entityLinks: $linkRepo,
            webhookSigningSecret: $webhookSecret,
            salesAutomationTrigger: static function (array $ev) use (&$automationEvents): void {
                $automationEvents[] = $ev;
            },
            clock: static fn (): DateTimeImmutable => $now,
        );

        $ks2InvoiceId = $iFinaLedgerByOperationId['01960000-0000-7000-8000-000000000701']['invoice_entity_id'];
        $jcs = new JcsCanonicalizer();
        $webhookBody = $jcs->canonicalizeValue([
            'event_type' => AiFinaReconciliationConsumer::EVENT_PAYMENT_RECONCILED,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'operation_id' => UuidV7::generate(),
            'invoice_entity_id' => $ks2InvoiceId,
            'payment_status' => 'paid',
            'local_entity_ref' => 'sales.deal:01960000-0000-7000-8000-000000000333',
            'doc_number' => 'KS2-14',
            'doc_date' => '2026-12-04',
            'total_net_minor' => 1000000,
            'total_vat_minor' => 220000,
            'total_gross_minor' => 1220000,
            'currency' => 'RUB',
        ], true);
        $ts = $now->getTimestamp();
        $whId = 'msg_01960000_pay_01';
        $sig = 'v1,'.base64_encode(hash_hmac('sha256', sprintf('%s.%d.%s', $whId, $ts, $webhookBody), $webhookSecret, true));

        $consumed = $consumer->consumeSignedWebhook(
            rawBody: $webhookBody,
            headers: [
                'webhook-id' => $whId,
                'webhook-timestamp' => (string) $ts,
                'webhook-signature' => $sig,
            ],
            nowUnix: $ts,
        );
        self::assertTrue($consumed['automation_triggered']);
        self::assertCount(1, $automationEvents);
        self::assertSame('payment_received', $automationEvents[0]['stage_trigger']);

        // 6. Control Totals reconciliation confirms diff_gross_minor === 0!
        $controlJob = new AiFinaControlTotalsJob(
            db: $conn,
            gateway: $gateway,
            clock: static fn (): DateTimeImmutable => $now,
        );
        $reconcileRun = $controlJob->run(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            accountingAccountCode: '62.01',
            periodStart: '2026-12-01',
            periodEnd: '2026-12-05',
            deadlineMonotonicNs: 20_000_000_000,
            nowMonotonicNs: 10_000_000_000,
        );

        self::assertSame('matched_zero_drift', $reconcileRun['status']);
        self::assertSame(0, $reconcileRun['diff_gross_minor']);
        self::assertSame([], $reconcileRun['missing_operation_ids']);
    }

    #[Test]
    public function timeoutEntersUncertainAndReconcilesByOperationIdWithoutDuplicatePost(): void
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryIntegrationConnection();
        $linkRepo = new PgExternalEntityLinkRepository($conn);

        $postAttempts = 0;
        $reconcileGetCalls = 0;
        $committedJournalId = '01960000-0000-7000-8000-000000000999';

        $gateway = new ProxymaSiblingGateway(
            transport: static function (array $req) use (&$postAttempts, &$reconcileGetCalls, $committedJournalId): array {
                $method = (string) ($req['method'] ?? '');
                $path = (string) ($req['path'] ?? '');

                if ($method === 'POST' && $path === '/federated/v1/documents/sync') {
                    ++$postAttempts;

                    // First POST committed inside iFina DB, but HTTP response timed out!
                    return ['timed_out' => true, 'status' => 504];
                }

                if ($method === 'GET' && str_starts_with($path, '/federated/v1/operations/')) {
                    ++$reconcileGetCalls;

                    return [
                        'status' => 200,
                        'body' => [
                            'journal_entry_id' => $committedJournalId,
                            'doc_number' => 'KS2-TIMEOUT-01',
                        ],
                    ];
                }

                return ['status' => 500];
            },
            webhookSigningSecret: 'whsec_test_timeout_secret',
            db: $conn,
        );

        $dispatcher = new AiFinaOutboxDispatcher(
            db: $conn,
            gateway: $gateway,
            entityLinks: $linkRepo,
            clock: static fn (): DateTimeImmutable => $now,
        );

        $doc = $this->makeKs2FinanceDocument('01960000-0000-7000-8000-000000000777');
        $_recorded = $dispatcher->recordFinanceDocumentReady($doc);

        // Pass 1: HTTP/mTLS timeout -> enters `uncertain`
        $pass1 = $dispatcher->dispatchBatch(self::ACCOUNT_ID, 10, 20_000_000_000, 10_000_000_000);
        self::assertCount(1, $pass1);
        self::assertSame('uncertain', $pass1[0]['delivery_state']);
        self::assertSame(1, $postAttempts);
        self::assertSame(0, $reconcileGetCalls);

        // Pass 2: reconciles `uncertain` via GET /federated/v1/operations/{operation_id} WITHOUT a 2nd POST!
        $pass2 = $dispatcher->dispatchBatch(self::ACCOUNT_ID, 10, 20_000_000_000, 10_000_000_000);
        self::assertCount(1, $pass2);
        self::assertSame('posted_confirmed', $pass2[0]['delivery_state']);
        self::assertTrue($pass2[0]['reconciled_without_repost']);
        self::assertSame(1, $postAttempts, 'Strictly zero duplicate POST requests after uncertain timeout!');
        self::assertSame(1, $reconcileGetCalls);

        $links = $linkRepo->findByLocalEntityRef(
            self::ACCOUNT_ID,
            self::COMPANY_ID,
            'construction.ks2_act:'.self::KS2_ID,
        );
        self::assertCount(1, $links);
        self::assertSame('aifina.posting_journal:'.$committedJournalId, $links[0]->externalEntityRef());
    }

    #[Test]
    public function staleFenceTokenCannotOverwriteNewerIntentState(): void
    {
        $now = new DateTimeImmutable('2026-12-04T10:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryIntegrationConnection();

        $gateway = new ProxymaSiblingGateway(
            transport: static fn (): array => [
                'status' => 200,
                'body' => [
                    'operation_count' => 0,
                    'net_minor' => 0,
                    'vat_minor' => 0,
                    'gross_minor' => 0,
                    'operation_ids' => [],
                ],
            ],
            webhookSigningSecret: 'whsec_test_fence_secret',
            db: $conn,
        );

        $dispatcher = new AiFinaOutboxDispatcher(
            db: $conn,
            gateway: $gateway,
            clock: static fn (): DateTimeImmutable => $now,
        );

        $doc = $this->makeKs2FinanceDocument('01960000-0000-7000-8000-000000000799');
        $intent = $dispatcher->recordFinanceDocumentReady($doc);
        $intentId = (string) $intent['id'];

        // Worker A claims batch -> fence_token = 1
        $workerAClaim = $dispatcher->claimBatchWithFence(self::ACCOUNT_ID, 1);
        self::assertSame(1, $workerAClaim[0]['fence_token']);

        // Simulate lease expiry and Worker B claiming batch -> fence_token = 2 and confirming posting
        $conn->expireAllIntentLeases();
        $workerBClaim = $dispatcher->claimBatchWithFence(self::ACCOUNT_ID, 1);
        self::assertSame(2, $workerBClaim[0]['fence_token']);

        $workerBApplied = $dispatcher->applyFencedOutcome(
            intentId: $intentId,
            expectedFenceToken: 2,
            nextDeliveryState: 'posted_confirmed',
            journalEntryId: '01960000-0000-7000-8000-000000000888',
            errorCode: null,
        );
        self::assertTrue($workerBApplied);

        // Delayed Worker A arrives late with stale fence_token = 1 -> MUST be rejected (false)!
        $staleWorkerAApplied = $dispatcher->applyFencedOutcome(
            intentId: $intentId,
            expectedFenceToken: 1,
            nextDeliveryState: 'uncertain',
            journalEntryId: null,
            errorCode: 'proxyma.upstream_timeout',
        );
        self::assertFalse($staleWorkerAApplied);
        self::assertSame('posted_confirmed', $conn->intentById($intentId)['delivery_state']);

        // Verify ControlTotalsJob detects drift when iFina returns 0 operations against 1 confirmed CRM operation
        $spawnedTasks = [];
        $controlJob = new AiFinaControlTotalsJob(
            db: $conn,
            gateway: $gateway,
            discrepancyTaskSpawner: static function (array $spec) use (&$spawnedTasks): string {
                $spawnedTasks[] = $spec;

                return '01960000-0000-7000-8000-000000000950';
            },
            clock: static fn (): DateTimeImmutable => $now,
        );

        $driftRun = $controlJob->run(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            accountingAccountCode: '62.01',
            periodStart: '2026-12-01',
            periodEnd: '2026-12-05',
            deadlineMonotonicNs: 20_000_000_000,
            nowMonotonicNs: 10_000_000_000,
        );
        self::assertSame('discrepancy_detected', $driftRun['status']);
        self::assertSame(1220000, $driftRun['diff_gross_minor']);
        self::assertSame('01960000-0000-7000-8000-000000000950', $driftRun['discrepancy_task_id']);
        self::assertCount(1, $spawnedTasks);
    }

    private function makeKs2FinanceDocument(string $operationId): FinanceDocumentReadyV1
    {
        $line = new FinanceDocumentLineV1(
            lineNo: 1,
            itemCode: 'FER-06-01-001',
            description: 'Устройство бетонных фундаментов',
            okeiUnitCode: '113',
            quantityFixed6: '10.000000',
            unitPriceNetMinor: 100000,
            netMinor: 1000000,
            vatRateCode: VatRateCode::Vat22,
            vatMinor: 220000,
            grossMinor: 1220000,
        );

        return new FinanceDocumentReadyV1(
            operationId: $operationId,
            idempotencyKey: 'ks2-idem-'.$operationId,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            sourceModuleSlug: 'construction',
            sourceEntityRef: EntityRef::of('construction.ks2_act', self::KS2_ID),
            documentRevision: 1,
            supersedesEntityRef: null,
            documentKind: FinanceDocumentKind::Ks2Act,
            documentNumber: 'KS2-14',
            documentDate: new DateTimeImmutable('2026-12-04', new DateTimeZone('UTC')),
            accountingDirection: 'receivable_sale',
            counterpartyCompanyRef: EntityRef::of('sales.company', self::COUNTERPARTY_ID),
            counterpartyInn: '7707083893',
            counterpartyKpp: '770701001',
            currency: 'RUB',
            totalNetMinor: 1000000,
            totalVatMinor: 220000,
            totalGrossMinor: 1220000,
            lines: [$line],
        );
    }
}

/**
 * Records raw tenant migration SQL statements for DDL & RLS verification.
 */
final class IntegrationDdlRecordingConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $statements = [];

    public function unprepared($query): bool
    {
        $this->statements[] = (string) $query;

        return true;
    }

    public function statement($query, $bindings = []): bool
    {
        $this->statements[] = (string) $query;

        return true;
    }

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { throw new \BadMethodCallException(); }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return true; }
    public function update($query, $bindings = []): int { return 0; }
    public function delete($query, $bindings = []): int { return 0; }
    public function affectingStatement($query, $bindings = []): int { return 0; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack($toLevel = null): void {}
    public function transactionLevel(): int { return 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'acc_01960000000070008000000000000042'; }
}

/**
 * Deterministic in-memory DML engine modeling `integration.aifina_sync_intents`,
 * `integration.aifina_export_cursors`, `integration.aifina_entity_links`, and `integration.aifina_reconciliation_runs`.
 */
final class InMemoryIntegrationConnection implements ConnectionInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $intents = [];

    /** @var array<string, array<string, mixed>> */
    private array $cursors = [];

    /** @var array<string, array<string, mixed>> */
    private array $links = [];

    /** @var list<array<string, mixed>> */
    public array $reconciliationRuns = [];

    private int $cursorIdentity = 0;
    private int $txDepth = 0;

    public function expireAllIntentLeases(): void
    {
        foreach ($this->intents as $id => $row) {
            $this->intents[$id]['locked_until'] = '2020-01-01T00:00:00.000000Z';
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function intentById(string $id): array
    {
        return $this->intents[$id] ?? [];
    }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        ++$this->txDepth;
        try {
            return $callback($this);
        } finally {
            --$this->txDepth;
        }
    }

    public function beginTransaction(): void { ++$this->txDepth; }
    public function commit(): void { $this->txDepth = max(0, $this->txDepth - 1); }
    public function rollBack($toLevel = null): void { $this->txDepth = 0; }
    public function transactionLevel(): int { return $this->txDepth; }

    public function statement($query, $bindings = []): bool
    {
        $sql = trim((string) $query);

        if (str_starts_with($sql, 'INSERT INTO integration.aifina_sync_intents')) {
            [$id, $acc, $comp, $opId, $idemKey, $evType, $srcRef, $rev, $accCode, $net, $vat, $gross, $json, $sha, $created, $updated] = $bindings;
            foreach ($this->intents as $existing) {
                if ($existing['account_id'] === $acc && $existing['company_id'] === $comp && $existing['idempotency_key'] === $idemKey) {
                    return true;
                }
            }
            ++$this->cursorIdentity;
            $this->intents[(string) $id] = [
                'id' => (string) $id,
                'account_id' => (string) $acc,
                'company_id' => (string) $comp,
                'operation_id' => (string) $opId,
                'idempotency_key' => (string) $idemKey,
                'source_event_type' => (string) $evType,
                'source_entity_ref' => (string) $srcRef,
                'document_revision' => (int) $rev,
                'accounting_account_code' => (string) $accCode,
                'total_net_minor' => (int) $net,
                'total_vat_minor' => (int) $vat,
                'total_gross_minor' => (int) $gross,
                'payload_jcs' => (string) $json,
                'payload_jcs_sha256' => (string) $sha,
                'delivery_state' => 'pending',
                'fence_token' => 0,
                'locked_until' => null,
                'attempt_count' => 0,
                'aifina_journal_entry_id' => null,
                'cursor_seq' => $this->cursorIdentity,
                'last_error_code' => null,
                'created_at' => (string) $created,
                'updated_at' => (string) $updated,
            ];

            return true;
        }

        if (str_starts_with($sql, 'UPDATE integration.aifina_sync_intents') && str_contains($sql, 'fence_token = ?') && str_contains($sql, 'locked_until = ?')) {
            [$state, $fence, $leaseIso, $attempt, $nowIso, $id] = $bindings;
            if (isset($this->intents[(string) $id])) {
                $this->intents[(string) $id]['delivery_state'] = (string) $state;
                $this->intents[(string) $id]['fence_token'] = (int) $fence;
                $this->intents[(string) $id]['locked_until'] = (string) $leaseIso;
                $this->intents[(string) $id]['attempt_count'] = (int) $attempt;
                $this->intents[(string) $id]['updated_at'] = (string) $nowIso;
            }

            return true;
        }

        if (str_starts_with($sql, 'INSERT INTO integration.aifina_export_cursors')) {
            [$acc, $comp, $stream, $seq, $ackOp, $receipt, $ackedAt, $updatedAt] = $bindings;
            $key = $acc.'|'.$comp.'|'.$stream;
            $prevSeq = $this->cursors[$key]['acked_cursor_seq'] ?? 0;
            $this->cursors[$key] = [
                'account_id' => (string) $acc,
                'company_id' => (string) $comp,
                'stream_code' => (string) $stream,
                'acked_cursor_seq' => max((int) $prevSeq, (int) $seq),
                'last_ack_operation_id' => (string) $ackOp,
                'last_ack_receipt_sha256' => (string) $receipt,
                'acked_at' => (string) $ackedAt,
                'updated_at' => (string) $updatedAt,
            ];

            return true;
        }

        if (str_starts_with($sql, 'INSERT INTO integration.aifina_entity_links')) {
            [$id, $acc, $comp, $extType, $extId, $docNo, $docDate, $status, $localRef, $role, $accCode, $net, $vat, $gross, $curr, $opId, $syncedAt] = $bindings;
            $uKey = implode('|', [$acc, $comp, $extType, $extId, $localRef, $role]);
            $existingId = $this->links[$uKey]['id'] ?? (string) $id;
            $this->links[$uKey] = [
                'id' => $existingId,
                'account_id' => (string) $acc,
                'company_id' => (string) $comp,
                'external_entity_type' => (string) $extType,
                'external_entity_id' => (string) $extId,
                'external_entity_ref' => $extType.':'.$extId,
                'external_doc_number' => (string) $docNo,
                'external_doc_date' => (string) $docDate,
                'external_status' => (string) $status,
                'local_entity_ref' => (string) $localRef,
                'link_role' => (string) $role,
                'accounting_account_code' => $accCode,
                'total_net_minor' => (int) $net,
                'total_vat_minor' => (int) $vat,
                'total_gross_minor' => (int) $gross,
                'currency' => (string) $curr,
                'last_operation_id' => (string) $opId,
                'last_synced_at' => (string) $syncedAt,
            ];

            return true;
        }

        if (str_starts_with($sql, 'INSERT INTO integration.aifina_reconciliation_runs')) {
            $this->reconciliationRuns[] = $bindings;

            return true;
        }

        return true;
    }

    public function affectingStatement($query, $bindings = []): int
    {
        $sql = trim((string) $query);

        if (str_contains($sql, 'AND fence_token = ?')) {
            [$nextState, $journalId, $errCode, $nowIso, $id, $expectedFence] = $bindings;
            $row = $this->intents[(string) $id] ?? null;
            if ($row === null || (int) $row['fence_token'] !== (int) $expectedFence || $row['delivery_state'] === 'posted_confirmed') {
                return 0;
            }
            $this->intents[(string) $id]['delivery_state'] = (string) $nextState;
            if ($journalId !== null) {
                $this->intents[(string) $id]['aifina_journal_entry_id'] = (string) $journalId;
            }
            $this->intents[(string) $id]['last_error_code'] = $errCode;
            $this->intents[(string) $id]['locked_until'] = null;
            $this->intents[(string) $id]['updated_at'] = (string) $nowIso;

            return 1;
        }

        if (str_contains($sql, "SET delivery_state = 'delivered_awaiting_posting'")) {
            [$nowIso, $acc, $comp, $afterSeq, $upToSeq] = $bindings;
            $count = 0;
            foreach ($this->intents as $id => $row) {
                if (
                    $row['account_id'] === $acc
                    && $row['company_id'] === $comp
                    && str_starts_with((string) $row['accounting_account_code'], '62')
                    && $row['cursor_seq'] > (int) $afterSeq
                    && $row['cursor_seq'] <= (int) $upToSeq
                    && in_array($row['delivery_state'], ['pending', 'in_flight'], true)
                ) {
                    $this->intents[$id]['delivery_state'] = 'delivered_awaiting_posting';
                    $this->intents[$id]['updated_at'] = (string) $nowIso;
                    ++$count;
                }
            }

            return $count;
        }

        if (str_contains($sql, "SET delivery_state = 'posted_confirmed'")) {
            [$journalId, $nowIso, $acc, $comp, $opId] = $bindings;
            $count = 0;
            foreach ($this->intents as $id => $row) {
                if ($row['account_id'] === $acc && $row['company_id'] === $comp && $row['operation_id'] === $opId) {
                    $this->intents[$id]['delivery_state'] = 'posted_confirmed';
                    $this->intents[$id]['aifina_journal_entry_id'] = (string) $journalId;
                    $this->intents[$id]['locked_until'] = null;
                    $this->intents[$id]['last_error_code'] = null;
                    $this->intents[$id]['updated_at'] = (string) $nowIso;
                    ++$count;
                }
            }

            return $count;
        }

        return 0;
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $sql = trim((string) $query);

        if (str_contains($sql, 'FROM integration.aifina_sync_intents') && str_contains($sql, 'WHERE account_id = ? AND company_id = ? AND idempotency_key = ?')) {
            [$acc, $comp, $idem] = $bindings;
            foreach ($this->intents as $row) {
                if ($row['account_id'] === $acc && $row['company_id'] === $comp && $row['idempotency_key'] === $idem) {
                    return [$row];
                }
            }

            return [];
        }

        if (str_contains($sql, 'FROM integration.aifina_sync_intents') && str_contains($sql, 'FOR UPDATE SKIP LOCKED')) {
            [$acc, $nowIso, $limit] = $bindings;
            $out = [];
            foreach ($this->intents as $row) {
                if ($row['account_id'] !== $acc) {
                    continue;
                }
                $claimable = $row['delivery_state'] === 'pending'
                    || (in_array($row['delivery_state'], ['in_flight', 'uncertain'], true) && ($row['locked_until'] === null || $row['locked_until'] <= (string) $nowIso));
                if ($claimable) {
                    $out[] = $row;
                }
            }
            usort($out, static fn (array $a, array $b): int => $a['cursor_seq'] <=> $b['cursor_seq']);

            return array_slice($out, 0, (int) $limit);
        }

        if (str_contains($sql, 'FROM integration.aifina_sync_intents') && str_contains($sql, 'AND cursor_seq <= ?')) {
            [$acc, $comp, $afterSeq, $upToSeq] = $bindings;
            $out = [];
            foreach ($this->intents as $row) {
                if (
                    $row['account_id'] === $acc
                    && $row['company_id'] === $comp
                    && str_starts_with((string) $row['accounting_account_code'], '62')
                    && $row['cursor_seq'] > (int) $afterSeq
                    && $row['cursor_seq'] <= (int) $upToSeq
                ) {
                    $out[] = $row;
                }
            }
            usort($out, static fn (array $a, array $b): int => $a['cursor_seq'] <=> $b['cursor_seq']);

            return $out;
        }

        if (str_contains($sql, 'FROM integration.aifina_sync_intents') && str_contains($sql, "accounting_account_code LIKE '62%'")) {
            [$acc, $comp, $afterSeq, $limit] = $bindings;
            $out = [];
            foreach ($this->intents as $row) {
                if (
                    $row['account_id'] === $acc
                    && $row['company_id'] === $comp
                    && str_starts_with((string) $row['accounting_account_code'], '62')
                    && $row['cursor_seq'] > (int) $afterSeq
                ) {
                    $out[] = $row;
                }
            }
            usort($out, static fn (array $a, array $b): int => $a['cursor_seq'] <=> $b['cursor_seq']);

            return array_slice($out, 0, (int) $limit);
        }

        if (str_contains($sql, 'FROM integration.aifina_sync_intents') && str_contains($sql, "delivery_state IN ('delivered_awaiting_posting', 'posted_confirmed', 'discrepancy_flagged')")) {
            [$acc, $comp, $accCode] = $bindings;
            $out = [];
            foreach ($this->intents as $row) {
                if (
                    $row['account_id'] === $acc
                    && $row['company_id'] === $comp
                    && $row['accounting_account_code'] === $accCode
                    && in_array($row['delivery_state'], ['delivered_awaiting_posting', 'posted_confirmed', 'discrepancy_flagged'], true)
                ) {
                    $out[] = $row;
                }
            }

            return $out;
        }

        if (str_contains($sql, 'FROM integration.aifina_export_cursors')) {
            [$acc, $comp, $stream] = $bindings;
            $key = $acc.'|'.$comp.'|'.$stream;

            return isset($this->cursors[$key]) ? [$this->cursors[$key]] : [];
        }

        if (str_contains($sql, 'FROM integration.aifina_entity_links') && str_contains($sql, 'AND local_entity_ref = ?')) {
            [$acc, $comp, $localRef] = $bindings;
            $out = [];
            foreach ($this->links as $row) {
                if ($row['account_id'] === $acc && $row['company_id'] === $comp && $row['local_entity_ref'] === $localRef) {
                    $out[] = $row;
                }
            }

            return $out;
        }

        return [];
    }

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { throw new \BadMethodCallException(); }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return true; }
    public function update($query, $bindings = []): int { return 0; }
    public function delete($query, $bindings = []): int { return 0; }
    public function unprepared($query): bool { return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'acc_01960000000070008000000000000042'; }
}
