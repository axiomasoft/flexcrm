<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\Commerce\Application\Actions\AutoIssueOrderOnDealWonAction;
use FlexCrm\Modules\Commerce\Application\Actions\AutoIssueOrderOnDealWonInput;
use FlexCrm\Modules\Commerce\Application\Actions\CreateQuoteFromDealAction;
use FlexCrm\Modules\Commerce\Application\Actions\CreateQuoteFromDealInput;
use FlexCrm\Modules\Commerce\Application\Actions\GenerateInvoicePdfAction;
use FlexCrm\Modules\Commerce\Application\Actions\GenerateInvoicePdfInput;
use FlexCrm\Modules\Commerce\Application\Actions\IssueOrderFromQuoteAction;
use FlexCrm\Modules\Commerce\Application\Actions\QuoteLineInput;
use FlexCrm\Modules\Commerce\Application\Actions\SubmitQuoteForApprovalAction;
use FlexCrm\Modules\Commerce\Application\Actions\SyncDealQuoteItemsAction;
use FlexCrm\Modules\Commerce\Application\Actions\SyncDealQuoteItemsInput;
use FlexCrm\Modules\Commerce\Application\Actions\SyncQuoteLineInput;
use FlexCrm\Modules\Commerce\Application\Actions\UpdateCustomerSubscriptionAction;
use FlexCrm\Modules\Commerce\Application\Queries\CheckWarehouseStockQuery;
use FlexCrm\Modules\Commerce\Application\Queries\GetQuoteQuery;
use FlexCrm\Modules\Commerce\Application\Queries\ListOrdersQuery;
use FlexCrm\Modules\Commerce\Application\Queries\ResolveProductPriceQuery;
use FlexCrm\Modules\Commerce\Application\Queries\SearchCommerceCatalogQuery;
use FlexCrm\Modules\Commerce\Application\Services\DealQuoteSnapshotSyncService;
use FlexCrm\Modules\Commerce\Application\Services\TaxRateResolverService;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzCatalogGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzOrderBillingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzPricingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzStockGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzSubscriptionGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\InvoiceDocumentExporter;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\ClientSubscription;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialQuoteSyncedEvent;
use FlexCrm\Modules\Commerce\Infrastructure\Files\WireInvoiceTypstExporter;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
use FlexCrm\Modules\Commerce\Infrastructure\Persistence\Pg\PgQuoteRepository;
use FlexCrm\Modules\Commerce\Presentation\Manifest\CommerceModuleManifest;
use FlexCrm\Modules\Sales\Application\Actions\SyncDealQuoteSnapshotAction;
use FlexCrm\Modules\Sales\Application\Actions\SyncDealQuoteSnapshotInput;
use FlexCrm\Modules\Sales\Domain\Contracts\DealRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

$root = dirname(__DIR__, 5);
require_once $root.'/packages/testing/tests/bootstrap.php';
require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
foreach ([
    '/modules/crm/Commerce/src/Domain/Problems/CommerceProblems.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/MoneyLineTotals.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/RationalVatRate.php',
    '/modules/crm/Commerce/src/Domain/Entities/QuoteLineItem.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialQuote.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialOrder.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialInvoice.php',
    '/modules/crm/Commerce/src/Domain/Entities/ClientSubscription.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialQuoteSyncedEvent.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialDocumentPostedEvent.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzCatalogGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzPricingGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzStockGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzSubscriptionGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/QuoteRepository.php',
    '/modules/crm/Commerce/src/Domain/Contracts/OrderRepository.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzOrderBillingGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/InvoiceDocumentExporter.php',
    '/modules/crm/Commerce/src/Infrastructure/Outbox/CommerceOutboxPublisher.php',
    '/modules/crm/Commerce/src/Infrastructure/Files/WireInvoiceTypstExporter.php',
    '/modules/crm/Commerce/src/Infrastructure/Persistence/Pg/PgQuoteRepository.php',
    '/modules/crm/Commerce/src/Application/Services/TaxRateResolverService.php',
    '/modules/crm/Commerce/src/Application/Services/DealQuoteSnapshotSyncService.php',
    '/modules/crm/Commerce/src/Application/Queries/SearchCommerceCatalogQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/ResolveProductPriceQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/CheckWarehouseStockQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/GetQuoteQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/ListOrdersQuery.php',
    '/modules/crm/Commerce/src/Application/Actions/CreateQuoteFromDealAction.php',
    '/modules/crm/Commerce/src/Application/Actions/SyncDealQuoteItemsAction.php',
    '/modules/crm/Commerce/src/Application/Actions/SubmitQuoteForApprovalAction.php',
    '/modules/crm/Commerce/src/Application/Actions/IssueOrderFromQuoteAction.php',
    '/modules/crm/Commerce/src/Application/Actions/GenerateInvoicePdfAction.php',
    '/modules/crm/Commerce/src/Application/Actions/UpdateCustomerSubscriptionAction.php',
    '/modules/crm/Commerce/src/Application/Actions/AutoIssueOrderOnDealWonAction.php',
    '/modules/crm/Commerce/src/Presentation/Manifest/CommerceModuleManifest.php',
    '/modules/crm/Sales/src/Domain/Contracts/DealRepository.php',
    '/modules/crm/Sales/src/Domain/Entities/DealQuoteSnapshot.php',
    '/modules/crm/Sales/src/Application/Actions/SyncDealQuoteSnapshotAction.php',
] as $file) {
    require_once $root.$file;
}

final class CommerceDealSyncAndOrderFlowTest extends TestCase
{
    public function testSyncDealQuoteItemsUpdatesSalesDealQuoteSnapshotsViaOutbox(): void
    {
        $ctx = $this->makeContext();
        $dealId = UuidV7::generate();
        $outboxConn = new RecordingOutboxConnection();
        $publisher = new CommerceOutboxPublisher($outboxConn);
        $quoteRepo = new FlowQuoteRepository();
        $taxRates = new TaxRateResolverService();
        $syncService = new DealQuoteSnapshotSyncService($publisher);

        $createAction = new CreateQuoteFromDealAction($quoteRepo, $taxRates, $syncService);
        $syncAction = new SyncDealQuoteItemsAction($quoteRepo, $taxRates, $syncService);

        $created = $createAction->execute(new CreateQuoteFromDealInput(
            dealId: $dealId,
            shipmentTaxDate: '2026-06-01',
            currency: 'RUB',
            lines: [
                new QuoteLineInput(
                    productRef: 'variant:crm-seat-pro',
                    title: 'Enterprise Seat',
                    qtyFixed6: '1.000000',
                    unitMinor: 10_000,
                ),
            ],
        ), $ctx);

        $synced = $syncAction->execute(new SyncDealQuoteItemsInput(
            quoteId: $created->quoteId,
            dealId: $dealId,
            expectedVersion: $created->version,
            lines: [
                new SyncQuoteLineInput(
                    productRef: 'variant:crm-seat-pro',
                    title: 'Enterprise Seat',
                    qtyFixed6: '3.000000',
                    unitMinor: 10_000,
                ),
            ],
            shipmentTaxDate: '2026-06-01',
        ), $ctx);

        self::assertSame(CommercialQuoteSyncedEvent::EVENT_TYPE, $synced->emittedEventType);
        self::assertSame(30_000, $synced->totalNetMinor);
        self::assertSame(6_600, $synced->totalVatMinor);
        self::assertSame(36_600, $synced->totalGrossMinor);
        self::assertCount(2, $outboxConn->publishedEvents);

        $latestEvent = $outboxConn->publishedEvents[1];
        self::assertSame('commerce.quote.synced.v1', $latestEvent['event_type']);

        // Replay event into Sales\SyncDealQuoteSnapshotAction -> sales.deal_quote_snapshots updated
        $salesDeals = new RecordingSalesDealRepo();
        $salesSyncAction = new SyncDealQuoteSnapshotAction($salesDeals);
        $payload = json_decode($latestEvent['payload_json'], true, 512, JSON_THROW_ON_ERROR);

        $snapshotOut = $salesSyncAction->execute(new SyncDealQuoteSnapshotInput(
            dealId: (string) $payload['deal_id'],
            commerceQuoteId: (string) $payload['commerce_quote_id'],
            quoteVersion: (int) $payload['quote_version'],
            totalNetMinor: (int) $payload['total_net_minor'],
            totalVatMinor: (int) $payload['total_vat_minor'],
            totalGrossMinor: (int) $payload['total_gross_minor'],
            currency: (string) $payload['currency'],
            snapshotJson: (string) $payload['snapshot_json'],
        ), $ctx);

        self::assertSame($created->quoteId, $snapshotOut->commerceQuoteId);
        self::assertSame(36_600, $snapshotOut->totalGrossMinor);
        self::assertCount(1, $salesDeals->snapshots);
        self::assertSame(30_000, $salesDeals->snapshots[0]['total_net_minor']);
        self::assertSame(6_600, $salesDeals->snapshots[0]['total_vat_minor']);
    }

    public function testAutoIssueOrderOnDealWonExportsTypstOutsidePgTransactionAndPublishesDocumentReady(): void
    {
        $ctx = $this->makeContext();
        $dealId = UuidV7::generate();
        $db = new RecordingOutboxConnection();
        $publisher = new CommerceOutboxPublisher($db);
        $orderRepo = new FlowOrderRepository();
        $quoteRepo = new FlowQuoteRepository();
        $billing = new StubCommerzBillingGateway();

        $txStateDuringExport = null;
        $exporter = new class($db, $txStateDuringExport) implements InvoiceDocumentExporter {
            public function __construct(
                private RecordingOutboxConnection $db,
                private ?bool &$txStateDuringExport,
            ) {}

            public function exportInvoicePdf(CommercialInvoice $invoice, CommercialOrder $order, ?string $correlationId = null): array
            {
                $this->txStateDuringExport = $this->db->transactionLevel() > 0;
                $inner = new WireInvoiceTypstExporter($this->db);

                return $inner->exportInvoicePdf($invoice, $order, $correlationId);
            }
        };

        $action = new AutoIssueOrderOnDealWonAction(
            orders: $orderRepo,
            quotes: $quoteRepo,
            orderBilling: $billing,
            exporter: $exporter,
            taxRates: new TaxRateResolverService(),
            outbox: $publisher,
            connection: $db,
        );

        $out = $action->execute(new AutoIssueOrderOnDealWonInput(
            dealId: $dealId,
            amountMinor: 122_000,
            amountCurrency: 'RUB',
            closedAt: '2026-07-10T10:00:00Z',
            shipmentTaxDate: '2026-07-10',
            taxMode: 'standard',
            vatIncluded: true,
        ), $ctx);

        self::assertFalse($txStateDuringExport, 'WireInvoiceTypstExporter MUST run outside open PG TX (TransactionState::isOpen === false).');
        self::assertFalse($out->idempotentReplay);
        self::assertNotSame('', $out->pdfFileNodeId);
        self::assertSame(100_000, $out->totalNetMinor);
        self::assertSame(22_000, $out->totalVatMinor);
        self::assertSame(122_000, $out->totalGrossMinor);
        self::assertCount(1, $db->publishedEvents);
        self::assertSame(CommercialDocumentPostedEvent::EVENT_TYPE, $db->publishedEvents[0]['event_type']);

        // Idempotent replay on duplicate sales.deal.won.v1 delivery
        $replay = $action->execute(new AutoIssueOrderOnDealWonInput(
            dealId: $dealId,
            amountMinor: 122_000,
            amountCurrency: 'RUB',
            closedAt: '2026-07-10T10:00:00Z',
            shipmentTaxDate: '2026-07-10',
        ), $ctx);
        self::assertTrue($replay->idempotentReplay);
        self::assertSame($out->orderId, $replay->orderId);
        self::assertCount(1, $db->publishedEvents);
    }

    public function testGenerateInvoicePdfRunsOutsidePgTxViaOperationPipelineAndCommitsPdfNodeId(): void
    {
        $ctx = $this->makeContext();
        $companyId = (string) $ctx->activeCompanyId?->value;
        $db = new RecordingOutboxConnection();
        $publisher = new CommerceOutboxPublisher($db);
        $orderRepo = new FlowOrderRepository();

        $totals = new \FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals(100_000, 22_000, 122_000, 'RUB');
        $order = new CommercialOrder(
            id: UuidV7::generate(),
            companyId: $companyId,
            dealId: UuidV7::generate(),
            quoteId: null,
            orderNumber: 'ORD-PDF-1',
            status: 'issued',
            shipmentTaxDate: '2026-07-10',
            currency: 'RUB',
            totals: $totals,
        );
        $orderRepo->saveOrder($order);

        $invoice = new CommercialInvoice(
            id: UuidV7::generate(),
            companyId: $companyId,
            orderId: $order->id,
            invoiceNumber: 'INV-PDF-1',
            status: 'draft',
            shipmentTaxDate: '2026-07-10',
            currency: 'RUB',
            totals: $totals,
            pdfFileNodeId: null,
        );
        $orderRepo->saveInvoice($invoice);

        $exportCalls = 0;
        $txStateDuringExport = null;
        $exporter = new class($db, $exportCalls, $txStateDuringExport) implements InvoiceDocumentExporter {
            public function __construct(
                private RecordingOutboxConnection $db,
                private int &$exportCalls,
                private ?bool &$txStateDuringExport,
            ) {}

            public function exportInvoicePdf(CommercialInvoice $invoice, CommercialOrder $order, ?string $correlationId = null): array
            {
                ++$this->exportCalls;
                $this->txStateDuringExport = $this->db->transactionLevel() > 0;
                $inner = new WireInvoiceTypstExporter($this->db);

                return $inner->exportInvoicePdf($invoice, $order, $correlationId);
            }
        };

        $action = new GenerateInvoicePdfAction(
            orders: $orderRepo,
            exporter: $exporter,
            outbox: $publisher,
            connection: $db,
        );

        $moduleSpec = (new SdkManifestBridge())->bridgeModuleManifest(new CommerceModuleManifest());
        $generatePdfSpec = null;
        foreach ($moduleSpec->operations as $op) {
            if ($op->operationId === 'commerce.invoices.generate_pdf') {
                $generatePdfSpec = $op;
                break;
            }
        }
        self::assertInstanceOf(CompiledOperationSpec::class, $generatePdfSpec);
        self::assertFalse($generatePdfSpec->transactional, 'commerce.invoices.generate_pdf MUST be transactional: false so S04 Wire export runs outside PG TX.');

        $pipeline = new OperationPipeline(
            hooks: new PipelineHooks(
                schemaValidatorFn: static function (array $decoded, array $schema): void {},
                scopeResolverFn: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $spec): ScopeContext => new ScopeContext(
                    gucPrefix: 'flexcrm',
                    accountId: $ctx->accountId->value,
                    incarnation: 'inc-1',
                    scopeId: $companyId,
                    scopeMode: ScopeMode::Scoped,
                    visibleScopeIds: [$companyId],
                    actorId: $ctx->actorUserId->value,
                    activeRoleId: $ctx->activeRoleId->value,
                    searchPath: SchemaSearchPath::from('commerce,ext'),
                ),
                tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
                permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
                flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
                confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded, ?string $ticket): void {},
                rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
                epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
                idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): null => null,
                idempotencyStoreFn: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, mixed $res): void {},
                inputHydratorFn: static fn (string $class, array $input): object => new GenerateInvoicePdfInput((string) $input['invoiceId']),
                handlerResolverFn: static fn (string $class): object => $action,
                flsReadProjectorFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $raw): array => $raw,
                dirtySetSignalerFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
                contextFactoryFn: static fn (ScopeContext $scope, OperationRequestEnvelope $env, CompiledOperationSpec $spec): object => $ctx,
            ),
            connection: $db,
        );

        // OperationPipeline invokes execute() outside PG TX (transactional: false); action exports PDF outside TX,
        // then commits pdf_file_node_id + commerce.invoice.issued.v1 + core.finance.document_ready.v1 in local $db->transaction().
        $envelope = new OperationRequestEnvelope(
            channel: OperationChannel::REST,
            rawJsonBody: '{}',
            routeParams: ['invoiceId' => $invoice->id],
            queryParams: [],
            headers: [],
            traceId: '0af7651916cd43dd8448eb211c80319c',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            idempotencyKey: null,
            approvalTicket: 'at1:approved',
        );
        $result = $pipeline->execute($generatePdfSpec, $envelope);

        self::assertSame(200, $result->httpStatus);
        self::assertSame(1, $exportCalls);
        self::assertFalse($txStateDuringExport, 'WireInvoiceTypstExporter MUST run outside open PG TX (TransactionState::isOpen === false).');
        self::assertSame(0, $db->transactionLevel());
        self::assertTrue($result->payload['renderedSynchronously']);
        self::assertNotNull($result->payload['pdfFileNodeId']);
        self::assertNotSame('', $result->payload['pdfFileNodeId']);

        $persisted = $orderRepo->findInvoiceById($companyId, $invoice->id);
        self::assertNotNull($persisted);
        self::assertSame($result->payload['pdfFileNodeId'], $persisted->pdfFileNodeId);

        self::assertCount(2, $db->publishedEvents);
        self::assertSame('commerce.invoice.issued.v1', $db->publishedEvents[0]['event_type']);
        self::assertSame(CommercialDocumentPostedEvent::EVENT_TYPE, $db->publishedEvents[1]['event_type']);

        $readyPayload = json_decode((string) $db->publishedEvents[1]['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($result->payload['pdfFileNodeId'], $readyPayload['pdf_file_node_id']);

        // Idempotent replay when pdf_file_node_id is already stored
        $replay = $action->execute(new GenerateInvoicePdfInput($invoice->id), $ctx);
        self::assertSame(1, $exportCalls);
        self::assertFalse($replay->renderedSynchronously);
        self::assertSame($result->payload['pdfFileNodeId'], $replay->pdfFileNodeId);
        self::assertCount(2, $db->publishedEvents);

        // S04 fail-closed guard: calling execute() directly inside an open PG transaction must abort before Typst export
        $freshInvoice = new CommercialInvoice(
            id: UuidV7::generate(),
            companyId: $companyId,
            orderId: $order->id,
            invoiceNumber: 'INV-PDF-2',
            status: 'draft',
            shipmentTaxDate: '2026-07-10',
            currency: 'RUB',
            totals: $totals,
            pdfFileNodeId: null,
        );
        $orderRepo->saveInvoice($freshInvoice);

        $db->beginTransaction();
        try {
            $_ignored = $action->execute(new GenerateInvoicePdfInput($freshInvoice->id), $ctx);
            self::fail('Expected S04 RuntimeException when GenerateInvoicePdfAction runs inside open PG transaction.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('S04 violation', $e->getMessage());
        } finally {
            $db->rollBack();
        }
        self::assertSame(1, $exportCalls);
    }

    public function testWireInvoiceTypstExporterBlocksCallInsideOpenPgTransaction(): void
    {
        $db = new RecordingOutboxConnection();
        $db->beginTransaction();

        $exporter = new WireInvoiceTypstExporter($db);
        $invoice = new CommercialInvoice(
            id: UuidV7::generate(),
            companyId: UuidV7::generate(),
            orderId: UuidV7::generate(),
            invoiceNumber: 'INV-1',
            status: 'draft',
            shipmentTaxDate: '2026-07-10',
            currency: 'RUB',
            totals: new \FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals(1000, 220, 1220, 'RUB'),
        );
        $order = new CommercialOrder(
            id: $invoice->orderId,
            companyId: $invoice->companyId,
            dealId: null,
            quoteId: null,
            orderNumber: 'ORD-1',
            status: 'issued',
            shipmentTaxDate: '2026-07-10',
            currency: 'RUB',
            totals: $invoice->totals,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('S04 violation');
        $exporter->exportInvoicePdf($invoice, $order);
    }

    public function testPgCheckConstraint23514MapsToInvalidTaxMathAndMigrationInstallsInitPlanRls(): void
    {
        // 1. SQLSTATE 23514 CHECK constraint violation maps to commerce.invalid_tax_math (422)
        $pdoError = new PDOException('CHECK constraint failed: net_minor + vat_minor = gross_minor', 23514);
        $queryEx = new QueryException('pgsql', 'INSERT INTO commerce.quote_line_items ...', [], $pdoError);
        $queryEx->errorInfo = ['23514', 0, 'check constraint violation'];
        $mapped = PgQuoteRepository::mapSqlException($queryEx);
        self::assertSame('commerce.invalid_tax_math', $mapped->errorCode);
        self::assertSame(422, $mapped->httpStatus());

        // Cross-tenant / cross-company query returns 0 rows (null) when scoped to another company
        $companyA = UuidV7::generate();
        $companyB = UuidV7::generate();
        $quoteRepo = new FlowQuoteRepository();
        $quoteA = new CommercialQuote(
            id: UuidV7::generate(),
            companyId: $companyA,
            dealId: UuidV7::generate(),
            quoteNumber: 'Q-ISOLATION-1',
            status: 'staged',
            shipmentTaxDate: '2026-06-01',
            currency: 'RUB',
            totals: new \FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals(1000, 220, 1220, 'RUB'),
        );
        $quoteRepo->save($quoteA);
        self::assertNotNull($quoteRepo->findById($companyA, $quoteA->id));
        self::assertNull($quoteRepo->findById($companyB, $quoteA->id));

        // 2. Migration DDL + 4-command InitPlan RLS on flexcrm.*
        $migration = require dirname(__DIR__, 2).'/src/Infrastructure/Migrations/2026_12_01_000706_polish_commerce_schema_and_vat_rational.php';
        $conn = new RecordingOutboxConnection();
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $conn, new RlsPolicyBuilder($conn, 'commerce'));

        $joinedSql = implode("\n", $conn->statements);
        self::assertStringContainsString('vat_rate_den > 0', $joinedSql);
        self::assertStringContainsString('gross_minor = net_minor + vat_minor', $joinedSql);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $joinedSql);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $joinedSql);
        self::assertStringContainsString('flexcrm.account_id', $joinedSql);
        self::assertStringContainsString('flexcrm.active_company_id', $joinedSql);
        self::assertStringContainsString('flexcrm.visible_company_ids', $joinedSql);
        self::assertStringNotContainsString('app.account_id', $joinedSql);

        foreach (['quotes', 'quote_line_items', 'orders', 'invoices', 'subscriptions'] as $table) {
            self::assertStringContainsString("\"{$table}_select\"", $joinedSql);
            self::assertStringContainsString("\"{$table}_insert\"", $joinedSql);
            self::assertStringContainsString("\"{$table}_update\"", $joinedSql);
            self::assertStringContainsString("\"{$table}_delete\"", $joinedSql);
        }

        // S08: quote_line_items permits company-scoped DELETE for PgQuoteRepository::replaceLines(),
        // while quotes/orders/invoices/subscriptions deny DELETE for runtime roles.
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE "commerce"."quote_line_items" TO "crm_core_runtime", "crm_core_worker";', $joinedSql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE ON TABLE "commerce"."quotes" TO "crm_core_runtime", "crm_core_worker";', $joinedSql);
        self::assertMatchesRegularExpression('/CREATE POLICY "quote_line_items_delete" ON "commerce"\."quote_line_items" AS PERMISSIVE FOR DELETE TO "crm_core_runtime", "crm_core_worker" USING \(\(SELECT NULLIF\(pg_catalog\.current_setting\(\'flexcrm\.account_id\'/', $joinedSql);
    }

    private function makeContext(): OperationContext
    {
        $companyId = SdkUuidV7::fromString(UuidV7::generate());

        return new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: $companyId,
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId->value],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['app:commerce'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'at1:'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}

final class RecordingOutboxConnection implements ConnectionInterface
{
    private int $txLevel = 0;

    /** @var list<string> */
    public array $statements = [];

    /** @var list<array<string, mixed>> */
    public array $publishedEvents = [];

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        $this->beginTransaction();
        try {
            $res = $callback($this);
            $this->commit();

            return $res;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function beginTransaction(): void { ++$this->txLevel; }
    public function commit(): void { if ($this->txLevel > 0) { --$this->txLevel; } }
    public function rollBack($toLevel = null): void { $this->txLevel = 0; }
    public function transactionLevel(): int { return $this->txLevel; }

    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
    {
        if (str_contains($query, 'publish_event_v1')) {
            $this->publishedEvents[] = [
                'event_id' => $bindings[0],
                'event_type' => $bindings[3],
                'payload_json' => $bindings[14],
            ];

            return (object) ['created_at' => '2026-07-10T10:00:00.000000+00:00'];
        }

        return null;
    }

    public function statement($query, $bindings = []): bool
    {
        $this->statements[] = $query;

        return true;
    }

    public function unprepared($query): bool
    {
        $this->statements[] = $query;

        return true;
    }

    public function table($table, $as = null): mixed { return null; }
    public function raw($value): mixed { return $value; }
    public function selectFromWriteConnection($query, $bindings = []): array { return []; }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return true; }
    public function update($query, $bindings = []): int { return 0; }
    public function delete($query, $bindings = []): int { return 0; }
    public function affectingStatement($query, $bindings = []): int { return 0; }
    public function pretend(Closure $callback): array { return []; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function getDatabaseName(): string { return 'acc_test'; }
}

final class FlowQuoteRepository implements QuoteRepository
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
            if ($quote->companyId === $companyId && $quote->dealId === $dealId) {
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

final class FlowOrderRepository implements OrderRepository
{
    /** @var array<string, CommercialOrder> */
    public array $orders = [];

    /** @var array<string, CommercialInvoice> */
    public array $invoices = [];

    /** @var array<string, ClientSubscription> */
    public array $subscriptions = [];

    public function findById(string $companyId, string $orderId): ?CommercialOrder
    {
        $o = $this->orders[$orderId] ?? null;

        return $o !== null && $o->companyId === $companyId ? $o : null;
    }

    public function findByDealId(string $companyId, string $dealId): ?CommercialOrder
    {
        foreach ($this->orders as $o) {
            if ($o->companyId === $companyId && $o->dealId === $dealId) {
                return $o;
            }
        }

        return null;
    }

    public function findByQuoteId(string $companyId, string $quoteId): ?CommercialOrder
    {
        foreach ($this->orders as $o) {
            if ($o->companyId === $companyId && $o->quoteId === $quoteId) {
                return $o;
            }
        }

        return null;
    }

    public function listByCompany(string $companyId, ?string $status = null, ?string $dealId = null, int $limit = 50, ?string $after = null): array
    {
        return array_values(array_filter(
            $this->orders,
            static fn (CommercialOrder $o): bool => $o->companyId === $companyId,
        ));
    }

    public function saveOrder(CommercialOrder $order): CommercialOrder
    {
        $this->orders[$order->id] = $order;

        return $order;
    }

    public function findInvoiceById(string $companyId, string $invoiceId): ?CommercialInvoice
    {
        $inv = $this->invoices[$invoiceId] ?? null;

        return $inv !== null && $inv->companyId === $companyId ? $inv : null;
    }

    public function findInvoiceByOrderId(string $companyId, string $orderId): ?CommercialInvoice
    {
        foreach ($this->invoices as $inv) {
            if ($inv->companyId === $companyId && $inv->orderId === $orderId) {
                return $inv;
            }
        }

        return null;
    }

    public function saveInvoice(CommercialInvoice $invoice): CommercialInvoice
    {
        $this->invoices[$invoice->id] = $invoice;

        return $invoice;
    }

    public function findSubscriptionById(string $companyId, string $subscriptionId): ?ClientSubscription
    {
        return $this->subscriptions[$subscriptionId] ?? null;
    }

    public function saveSubscriptionWithVersion(ClientSubscription $subscription, int $expectedVersion): ClientSubscription
    {
        $this->subscriptions[$subscription->id] = $subscription;

        return $subscription;
    }
}

final class StubCommerzBillingGateway implements CommerzOrderBillingGateway
{
    public function createAndPlaceOrder(string $companyId, ?string $quoteId, array $lines, string $currency, string $shipmentTaxDate, ?string $dealId = null, ?string $idempotencyKey = null): array
    {
        return ['commerz_order_ref' => 'order:'.UuidV7::generate(), 'order_number' => 'ORD-2026-001', 'status' => 'issued'];
    }

    public function issueInvoiceForOrder(string $companyId, string $orderId, string $shipmentTaxDate): array
    {
        return ['commerz_invoice_ref' => 'inv:'.UuidV7::generate(), 'invoice_number' => 'INV-2026-001', 'status' => 'issued'];
    }

    public function listOrders(string $companyId, ?string $status = null, ?string $dealId = null, int $limit = 50, ?string $after = null): array
    {
        return [];
    }
}

final class RecordingSalesDealRepo implements DealRepository
{
    /** @var list<array<string, mixed>> */
    public array $snapshots = [];

    public function findById(string $companyId, string $dealId): ?array { return null; }
    public function findForUpdate(string $companyId, string $dealId): ?array { return null; }
    public function create(array $attributes, OperationContext $ctx): array { return $attributes; }
    public function saveWithVersion(string $companyId, string $dealId, int $expectedVersion, array $changes): array { return $changes; }
    public function saveStageTransition(string $companyId, string $dealId, int $expectedVersion, array $changes): array { return []; }
    public function publishEvent(DomainEvent $event, OperationContext $ctx): void {}
    public function search(string $companyId, ?string $query = null, ?string $pipelineId = null, ?string $stageId = null, int $limit = 25, ?string $after = null): array { return []; }
    public function pipelineAnalytics(string $companyId, ?string $pipelineId = null): array { return []; }
    public function saveQuoteSnapshot(array $snapshot): array
    {
        $this->snapshots[] = $snapshot;

        return $snapshot;
    }
}
