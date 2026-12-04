<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Services\TaxRateResolverService;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzOrderBillingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\InvoiceDocumentExporter;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class AutoIssueOrderOnDealWonInput
{
    public function __construct(
        public string $dealId,
        public int $amountMinor,
        public string $amountCurrency = 'RUB',
        public string $closedAt = '',
        public ?string $workflowExecutionId = null,
        public ?string $shipmentTaxDate = null,
        public string $taxMode = 'standard',
        public bool $vatIncluded = true,
    ) {}
}

final readonly class AutoIssueOrderOnDealWonOutput
{
    public function __construct(
        public string $orderId,
        public string $invoiceId,
        public string $dealId,
        public string $orderNumber,
        public string $invoiceNumber,
        public string $pdfFileNodeId,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency,
        public bool $idempotentReplay,
    ) {}
}

/**
 * Outbox consumer for `sales.deal.won.v1` (`DealWonFinalized`):
 * 1. TX1: Idempotently issues commercial order & invoice from primary quote (or deal amount).
 * 2. Outside PG TX (`S04`, `TransactionState::isOpen($db) === false`): Exports Typst PDF via `WireInvoiceTypstExporter`.
 * 3. TX2: Saves `pdf_file_node_id` and publishes `core.finance.document_ready.v1` for Verticals/Accounting & iFina.
 */
final readonly class AutoIssueOrderOnDealWonAction
{
    /** @var (Closure(): ConnectionInterface)|null */
    private ?Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)|null  $connection
     */
    public function __construct(
        private OrderRepository $orders,
        private QuoteRepository $quotes,
        private CommerzOrderBillingGateway $orderBilling,
        private InvoiceDocumentExporter $exporter,
        private TaxRateResolverService $taxRates = new TaxRateResolverService(),
        private ?CommerceOutboxPublisher $outbox = null,
        ConnectionInterface|Closure|null $connection = null,
    ) {
        $this->connection = match (true) {
            $connection instanceof Closure => $connection,
            $connection instanceof ConnectionInterface => static fn (): ConnectionInterface => $connection,
            default => null,
        };
    }

    #[\NoDiscard]
    public function execute(AutoIssueOrderOnDealWonInput $input, OperationContext $ctx): AutoIssueOrderOnDealWonOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Auto-issuing an order on deal won requires an active company scope.',
        );

        $db = $this->connection !== null ? ($this->connection)() : null;
        if ($db !== null) {
            ExternalIoGuard::assertOutsideTransaction($db, 'commerce.auto_issue_deal_won');
        }

        // Step 1 (TX1): Create or fetch existing order & invoice idempotently.
        $step1 = function () use ($companyId, $input): array {
            $existingOrder = $this->orders->findByDealId($companyId, $input->dealId);
            if ($existingOrder !== null) {
                $existingInvoice = $this->orders->findInvoiceByOrderId($companyId, $existingOrder->id);
                if ($existingInvoice !== null && $existingInvoice->pdfFileNodeId !== null) {
                    return [
                        'order' => $existingOrder,
                        'invoice' => $existingInvoice,
                        'replay' => true,
                    ];
                }

                if ($existingInvoice === null) {
                    $invoiced = $this->orderBilling->issueInvoiceForOrder($companyId, $existingOrder->id, $existingOrder->shipmentTaxDate);
                    $existingInvoice = $this->orders->saveInvoice(new CommercialInvoice(
                        id: UuidV7::generate(),
                        companyId: $companyId,
                        orderId: $existingOrder->id,
                        invoiceNumber: $invoiced['invoice_number'],
                        status: 'draft',
                        shipmentTaxDate: $existingOrder->shipmentTaxDate,
                        currency: $existingOrder->currency,
                        totals: $existingOrder->totals,
                        createdAt: gmdate('Y-m-d\TH:i:s\Z'),
                    ));
                }

                return [
                    'order' => $existingOrder,
                    'invoice' => $existingInvoice,
                    'replay' => false,
                ];
            }

            $quote = $this->quotes->findPrimaryForDeal($companyId, $input->dealId);
            $taxDate = $input->shipmentTaxDate
                ?? $quote?->shipmentTaxDate
                ?? ($input->closedAt !== '' ? substr($input->closedAt, 0, 10) : gmdate('Y-m-d'));

            if ($quote !== null) {
                $lines = $quote->lines;
                $totals = $quote->totals;
                $currency = $quote->currency;
                $quoteId = $quote->id;
            } else {
                $currency = strtoupper(trim($input->amountCurrency));
                $vatRate = $this->taxRates->resolveForDate($taxDate, $input->taxMode, $input->vatIncluded);
                $totals = $vatRate->computeLineTotals($input->amountMinor, $currency);
                $orderLineId = UuidV7::generate();
                $lines = [
                    new QuoteLineItem(
                        id: $orderLineId,
                        companyId: $companyId,
                        quoteId: $input->dealId,
                        lineNo: 1,
                        productRef: 'deal:'.$input->dealId,
                        title: 'Deal settlement #'.$input->dealId,
                        sku: null,
                        qtyFixed6: '1.000000',
                        unitMinor: $input->amountMinor,
                        vatRate: $vatRate,
                        totals: $totals,
                    ),
                ];
                $quoteId = null;
            }

            $placed = $this->orderBilling->createAndPlaceOrder(
                companyId: $companyId,
                quoteId: $quoteId,
                lines: $lines,
                currency: $currency,
                shipmentTaxDate: $taxDate,
                dealId: $input->dealId,
                idempotencyKey: 'deal-won:'.$input->dealId,
            );

            $order = $this->orders->saveOrder(new CommercialOrder(
                id: UuidV7::generate(),
                companyId: $companyId,
                dealId: $input->dealId,
                quoteId: $quoteId,
                orderNumber: $placed['order_number'],
                status: $placed['status'],
                shipmentTaxDate: $taxDate,
                currency: $currency,
                totals: $totals,
                lines: $lines,
                commerzOrderRef: $placed['commerz_order_ref'],
                version: 1,
                createdAt: gmdate('Y-m-d\TH:i:s\Z'),
            ));

            $invoiced = $this->orderBilling->issueInvoiceForOrder($companyId, $order->id, $taxDate);
            $invoice = $this->orders->saveInvoice(new CommercialInvoice(
                id: UuidV7::generate(),
                companyId: $companyId,
                orderId: $order->id,
                invoiceNumber: $invoiced['invoice_number'],
                status: 'draft',
                shipmentTaxDate: $taxDate,
                currency: $currency,
                totals: $totals,
                createdAt: gmdate('Y-m-d\TH:i:s\Z'),
            ));

            if ($quote !== null && $quote->status !== 'converted') {
                $_converted = $this->quotes->saveWithVersion($quote->markConverted(), $quote->version);
            }

            return [
                'order' => $order,
                'invoice' => $invoice,
                'replay' => false,
            ];
        };

        /** @var array{order: CommercialOrder, invoice: CommercialInvoice, replay: bool} $tx1Result */
        $tx1Result = $db !== null ? $db->transaction($step1) : $step1();
        $order = $tx1Result['order'];
        $invoice = $tx1Result['invoice'];

        if ($tx1Result['replay']) {
            return new AutoIssueOrderOnDealWonOutput(
                orderId: $order->id,
                invoiceId: $invoice->id,
                dealId: $input->dealId,
                orderNumber: $order->orderNumber,
                invoiceNumber: $invoice->invoiceNumber,
                pdfFileNodeId: (string) $invoice->pdfFileNodeId,
                totalNetMinor: $invoice->totals->netMinor,
                totalVatMinor: $invoice->totals->vatMinor,
                totalGrossMinor: $invoice->totals->grossMinor,
                currency: $invoice->currency,
                idempotentReplay: true,
            );
        }

        // Step 2 (Outside PG TX per S04): Export Typst PDF in apps/files.
        if ($db !== null) {
            ExternalIoGuard::assertOutsideTransaction($db, 'apps.files.typst_render_invoice');
        }
        $exported = $this->exporter->exportInvoicePdf($invoice, $order, $ctx->operationId->value);
        $issuedInvoice = $invoice->withPdfNode($exported['file_node_id'], gmdate('Y-m-d\TH:i:s\Z'));

        // Step 3 (TX2): Persist pdf_file_node_id and emit core.finance.document_ready.v1.
        $step3 = function () use ($issuedInvoice, $order, $companyId, $input, $ctx): CommercialInvoice {
            $persisted = $this->orders->saveInvoice($issuedInvoice);
            if ($this->outbox !== null) {
                $event = new CommercialDocumentPostedEvent(
                    accountId: $ctx->accountId->value,
                    companyId: $companyId,
                    documentKind: 'invoice',
                    documentId: $persisted->id,
                    documentNumber: $persisted->invoiceNumber,
                    orderId: $order->id,
                    quoteId: $order->quoteId,
                    dealId: $input->dealId,
                    shipmentTaxDate: $persisted->shipmentTaxDate,
                    totalNetMinor: $persisted->totals->netMinor,
                    totalVatMinor: $persisted->totals->vatMinor,
                    totalGrossMinor: $persisted->totals->grossMinor,
                    currency: $persisted->currency,
                    pdfFileNodeId: $persisted->pdfFileNodeId,
                );
                $_receipt = $this->outbox->publishDomainEvent(
                    event: $event,
                    ctx: $ctx,
                    eventTypeOverride: CommercialDocumentPostedEvent::EVENT_TYPE,
                    revision: 1,
                );
            }

            return $persisted;
        };

        $finalInvoice = $db !== null ? $db->transaction($step3) : $step3();

        return new AutoIssueOrderOnDealWonOutput(
            orderId: $order->id,
            invoiceId: $finalInvoice->id,
            dealId: $input->dealId,
            orderNumber: $order->orderNumber,
            invoiceNumber: $finalInvoice->invoiceNumber,
            pdfFileNodeId: (string) $finalInvoice->pdfFileNodeId,
            totalNetMinor: $finalInvoice->totals->netMinor,
            totalVatMinor: $finalInvoice->totals->vatMinor,
            totalGrossMinor: $finalInvoice->totals->grossMinor,
            currency: $finalInvoice->currency,
            idempotentReplay: false,
        );
    }
}
