<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Application\Actions\GenerateInvoicePdfAction;
use FlexCrm\Modules\Commerce\Application\Actions\GenerateInvoicePdfInput;
use FlexCrm\Modules\Commerce\Domain\Contracts\InvoiceDocumentExporter;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\ClientSubscription;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceSnapshot;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\AuthoritativeInvoiceSnapshotSource;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceDraftBasisResolver;
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\FinanceDocumentEventAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
require_once $repoRoot.'/apps/crm/vendor/autoload.php';
foreach ([
    '/modules/crm/Commerce/src/Domain/Problems/CommerceProblems.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/MoneyLineTotals.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/RationalVatRate.php',
    '/modules/crm/Commerce/src/Domain/Entities/QuoteLineItem.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialOrder.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialInvoice.php',
    '/modules/crm/Commerce/src/Domain/Entities/ClientSubscription.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialDocumentPostedEvent.php',
    '/modules/crm/Commerce/src/Domain/Contracts/OrderRepository.php',
    '/modules/crm/Commerce/src/Domain/Contracts/InvoiceDocumentExporter.php',
    '/modules/crm/Commerce/src/Infrastructure/Outbox/CommerceOutboxPublisher.php',
    '/modules/crm/Commerce/src/Application/Actions/GenerateInvoicePdfAction.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceLine.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceSnapshot.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/AuthoritativeInvoiceSnapshotSource.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/ResolvedDraftBasis.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/CommerceDraftBasisResolver.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/EventResolutionResult.php',
    '/modules/crm/Commerce/src/Infrastructure/AiFina/FinanceDocumentEventAdapter.php',
] as $rel) {
    require_once $repoRoot.$rel;
}

/**
 * Z294 Commerce-side regression suite verifying separation of PDF rendering,
 * issuance evidence, accounting posting receipt, and delivery confirmation.
 *
 * Explicit neighbor stubs:
 * - `StubOutboxConnection` records `publish_event_v1` SQL payloads without a live PG server.
 * - `InMemoryOrderRepository` stores one order and invoice in memory.
 * - `StubPdfExporter` returns a synthetic `apps/files` PDF file node ID.
 * - `NullSnapshotSource` satisfies `FinanceDocumentEventAdapter` constructor for event-type rejection tests.
 */
final class SubsequentOperationsSeparationTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01940000-0000-7000-8000-000000000002';
    private const string DEAL_ID = '01940000-0000-7000-8000-000000000012';
    private const string ORDER_ID = '01940000-0000-7000-8000-000000000025';
    private const string INVOICE_ID = '01940000-0000-7000-8000-000000000020';
    private const string PDF_NODE_ID = '01940000-0000-7000-8000-0000000000f1';

    public function testGenerateInvoicePdfRecordsDeviationWherePdfUnconditionallyMarksIssuedWithoutEvidence(): void
    {
        $totals = new MoneyLineTotals(netMinor: 27_910, vatMinor: 6_140, grossMinor: 34_050, currency: 'RUB');
        $order = new CommercialOrder(
            id: self::ORDER_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            quoteId: null,
            orderNumber: 'ORD-184',
            status: 'draft',
            shipmentTaxDate: '2026-12-26',
            currency: 'RUB',
            totals: $totals,
            lines: [],
            commerzOrderRef: 'commerz:ord:184',
            version: 1,
            createdAt: '2026-12-26T10:00:00Z',
        );
        $invoice = new CommercialInvoice(
            id: self::INVOICE_ID,
            companyId: self::COMPANY_ID,
            orderId: self::ORDER_ID,
            invoiceNumber: 'INV-184',
            status: 'draft',
            shipmentTaxDate: '2026-12-26',
            currency: 'RUB',
            totals: $totals,
            pdfFileNodeId: null,
            issuedAt: null,
            createdAt: '2026-12-26T10:00:00Z',
        );

        $repo = new InMemoryOrderRepository($order, $invoice);
        $db = new StubOutboxConnection();
        $exporter = new StubPdfExporter(self::PDF_NODE_ID);
        $action = new GenerateInvoicePdfAction(
            orders: $repo,
            exporter: $exporter,
            outbox: new CommerceOutboxPublisher($db),
            connection: $db,
        );

        $output = $action->execute(
            new GenerateInvoicePdfInput(invoiceId: self::INVOICE_ID),
            $this->makeContext(self::COMPANY_ID),
        );

        self::assertTrue($output->renderedSynchronously);
        self::assertSame(self::PDF_NODE_ID, $output->pdfFileNodeId);
        // Live code deviation (D1 in C53a): CommercialInvoice::withPdfNode() unconditionally sets
        // status='issued' and issuedAt at PDF export time without separate issuance confirmation.
        self::assertSame('issued', $output->status);
        self::assertNotNull($repo->invoice->issuedAt);
        self::assertSame(1, $exporter->calls);

        // Two outbox events are emitted from the same PDF step with identical CommercialDocumentPostedEvent payload.
        $eventTypes = array_column($db->publishedEvents, 'event_type');
        self::assertSame([
            'commerce.invoice.issued.v1',
            CommercialDocumentPostedEvent::EVENT_TYPE,
        ], $eventTypes);

        foreach ($db->publishedEvents as $published) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $published['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(self::PDF_NODE_ID, $payload['pdf_file_node_id']);
            self::assertSame(34_050, $payload['total_gross_minor']);

            // Missing authoritative issuance/basis fields in CommercialDocumentPostedEvent.
            self::assertArrayNotHasKey('lines', $payload);
            self::assertArrayNotHasKey('document_revision', $payload);
            self::assertArrayNotHasKey('settlement_part_id', $payload);
            self::assertArrayNotHasKey('issuance_evidence_id', $payload);
            self::assertArrayNotHasKey('issued_at', $payload);

            // Zero accounting posting receipt / group evidence.
            self::assertArrayNotHasKey('cmd_receipt_id', $payload);
            self::assertArrayNotHasKey('posting_group_id', $payload);
            self::assertArrayNotHasKey('journal_entry_id', $payload);

            // Zero channel delivery / human confirmation evidence.
            self::assertArrayNotHasKey('delivery_id', $payload);
            self::assertArrayNotHasKey('delivery_channel', $payload);
            self::assertArrayNotHasKey('delivery_status', $payload);
            self::assertArrayNotHasKey('recipient', $payload);
            self::assertArrayNotHasKey('human_confirmation_id', $payload);
            self::assertArrayNotHasKey('provider_message_id', $payload);
        }

        // Idempotent replay after PDF already exists emits zero additional events and zero extra renders.
        $replay = $action->execute(
            new GenerateInvoicePdfInput(invoiceId: self::INVOICE_ID),
            $this->makeContext(self::COMPANY_ID),
        );
        self::assertFalse($replay->renderedSynchronously);
        self::assertSame(1, $exporter->calls);
        self::assertCount(2, $db->publishedEvents);
    }

    public function testGenerateInvoicePdfFailsClosedWithoutActiveCompany(): void
    {
        $totals = new MoneyLineTotals(netMinor: 27_910, vatMinor: 6_140, grossMinor: 34_050, currency: 'RUB');
        $order = new CommercialOrder(
            id: self::ORDER_ID,
            companyId: self::COMPANY_ID,
            dealId: self::DEAL_ID,
            quoteId: null,
            orderNumber: 'ORD-184',
            status: 'draft',
            shipmentTaxDate: '2026-12-26',
            currency: 'RUB',
            totals: $totals,
            lines: [],
            commerzOrderRef: 'commerz:ord:184',
            version: 1,
            createdAt: '2026-12-26T10:00:00Z',
        );
        $invoice = new CommercialInvoice(
            id: self::INVOICE_ID,
            companyId: self::COMPANY_ID,
            orderId: self::ORDER_ID,
            invoiceNumber: 'INV-184',
            status: 'draft',
            shipmentTaxDate: '2026-12-26',
            currency: 'RUB',
            totals: $totals,
        );
        $repo = new InMemoryOrderRepository($order, $invoice);
        $db = new StubOutboxConnection();
        $exporter = new StubPdfExporter(self::PDF_NODE_ID);
        $action = new GenerateInvoicePdfAction(
            orders: $repo,
            exporter: $exporter,
            outbox: new CommerceOutboxPublisher($db),
            connection: $db,
        );

        try {
            $_ = $action->execute(new GenerateInvoicePdfInput(invoiceId: self::INVOICE_ID), $this->makeContext(null));
            self::fail('Expected commerce.active_company_required');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.active_company_required', $problem->errorCode);
        }

        self::assertSame(0, $exporter->calls);
        self::assertSame('draft', $repo->invoice->status);
        self::assertCount(0, $db->publishedEvents);
    }

    public function testFinanceEventAdapterRejectsPdfEmittedInvoiceIssuedEvent(): void
    {
        $canonicalizer = new JcsCanonicalizer();
        $adapter = new FinanceDocumentEventAdapter(
            snapshotSource: new NullSnapshotSource(),
            basisResolver: new CommerceDraftBasisResolver($canonicalizer),
            canonicalizer: $canonicalizer,
        );
        $payload = [
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'document_kind' => 'invoice',
            'document_id' => self::INVOICE_ID,
            'document_number' => 'INV-184',
            'order_id' => self::ORDER_ID,
            'quote_id' => null,
            'deal_id' => self::DEAL_ID,
            'shipment_tax_date' => '2026-12-26',
            'total_net_minor' => 27_910,
            'total_vat_minor' => 6_140,
            'total_gross_minor' => 34_050,
            'currency' => 'RUB',
            'pdf_file_node_id' => self::PDF_NODE_ID,
            'posted_at' => '2026-12-26T10:05:00Z',
        ];
        $envelope = new EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'commerce.invoice.issued.v1',
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('2026-12-26T10:05:00Z', new DateTimeZone('UTC')),
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'company',
            originScopeId: self::COMPANY_ID,
            actorType: 'human',
            actorId: UuidV7::generate(),
            activeRoleId: UuidV7::generate(),
            orderingKey: 'commerce:document:'.self::INVOICE_ID,
            orderingSeq: 1,
            revision: 1,
            payloadSha256: JcsDigest::ofCanonical($canonicalizer->canonicalizeValue($payload, true))->value,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            causationId: UuidV7::generate(),
            correlationId: UuidV7::generate(),
            payload: $payload,
        );

        try {
            $_ = $adapter->resolveFromEnvelope(
                envelope: $envelope,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                installationId: 'inst-cloud-01',
                environment: 'cloud',
                tenantOrgId: 'org_01J00000000000000000000001',
                externalSystem: 'EXT_DEALS',
                settlementPartId: 'P3',
                operationId: UuidV7::generate(),
                expectedDealId: self::DEAL_ID,
            );
            self::fail('Expected commerce.unsupported_event_type');
        } catch (DomainProblem $problem) {
            self::assertSame('commerce.unsupported_event_type', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }
    }

    private function makeContext(?string $companyId): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: $companyId !== null ? SdkUuidV7::fromString($companyId) : null,
            companyMode: $companyId !== null ? 'scoped' : 'none',
            visibleCompanyIds: $companyId !== null ? [$companyId] : [],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['app:commerce'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'at1:'.UuidV7::generate(),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}

final class StubPdfExporter implements InvoiceDocumentExporter
{
    public int $calls = 0;

    public function __construct(private readonly string $fileNodeId) {}

    public function exportInvoicePdf(CommercialInvoice $invoice, CommercialOrder $order, ?string $correlationId = null): array
    {
        ++$this->calls;

        return [
            'file_node_id' => $this->fileNodeId,
            'sha256' => str_repeat('a', 64),
            'mime_type' => 'application/pdf',
        ];
    }
}

final class NullSnapshotSource implements AuthoritativeInvoiceSnapshotSource
{
    public function findExactRevision(
        string $accountId,
        string $companyId,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $revision,
    ): ?AuthoritativeInvoiceSnapshot {
        return null;
    }

    public function listAvailableRevisions(
        string $accountId,
        string $companyId,
        string $sourceInvoiceId,
        string $settlementPartId,
    ): array {
        return [];
    }
}

final class InMemoryOrderRepository implements OrderRepository
{
    public function __construct(
        public CommercialOrder $order,
        public CommercialInvoice $invoice,
    ) {}

    public function findById(string $companyId, string $orderId): ?CommercialOrder
    {
        return $this->order->companyId === $companyId && $this->order->id === $orderId ? $this->order : null;
    }

    public function findByDealId(string $companyId, string $dealId): ?CommercialOrder { return null; }
    public function findByQuoteId(string $companyId, string $quoteId): ?CommercialOrder { return null; }
    public function listByCompany(string $companyId, ?string $status = null, ?string $dealId = null, int $limit = 50, ?string $after = null): array { return []; }
    public function saveOrder(CommercialOrder $order): CommercialOrder { $this->order = $order; return $order; }

    public function findInvoiceById(string $companyId, string $invoiceId): ?CommercialInvoice
    {
        return $this->invoice->companyId === $companyId && $this->invoice->id === $invoiceId ? $this->invoice : null;
    }

    public function findInvoiceByOrderId(string $companyId, string $orderId): ?CommercialInvoice { return null; }
    public function saveInvoice(CommercialInvoice $invoice): CommercialInvoice { $this->invoice = $invoice; return $invoice; }
    public function findSubscriptionById(string $companyId, string $subscriptionId): ?ClientSubscription { return null; }
    public function saveSubscriptionWithVersion(ClientSubscription $subscription, int $expectedVersion): ClientSubscription { return $subscription; }
}

final class StubOutboxConnection implements ConnectionInterface
{
    private int $txLevel = 0;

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

            return (object) ['created_at' => '2026-12-26T10:05:00.000000+00:00'];
        }

        return null;
    }

    public function statement($query, $bindings = []): bool { return true; }
    public function unprepared($query): bool { return true; }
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
