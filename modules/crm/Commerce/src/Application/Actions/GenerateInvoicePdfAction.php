<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\InvoiceDocumentExporter;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;

final readonly class GenerateInvoicePdfInput
{
    public function __construct(
        #[FromRoute]
        public string $invoiceId,
    ) {}
}

final readonly class GenerateInvoicePdfOutput
{
    public function __construct(
        public string $invoiceId,
        public string $orderId,
        public string $invoiceNumber,
        public string $status,
        public ?string $pdfFileNodeId,
        public bool $renderedSynchronously,
    ) {}
}

#[Operation(
    id: 'commerce.invoices.generate_pdf',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Generate an invoice Typst PDF in apps/files outside PG TX and emit core.finance.document_ready.v1.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/commerce/invoices/{invoiceId}/generate-pdf')]
#[ExposeWire(path: '/internal/v1/commerce/invoices/generate-pdf', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'commerce_generate_invoice_pdf',
    description: 'Render invoice Typst PDF in apps/files outside PG TX (requires HITL ConfirmationGate <=300s).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.invoice.issue', resourceParam: 'invoiceId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class GenerateInvoicePdfAction
{
    public const string EVENT_PDF_RENDER_REQUESTED = 'commerce.invoice.pdf_render_requested.v1';

    /** @var (Closure(): ConnectionInterface)|null */
    private ?Closure $connection;

    /**
     * @param  ConnectionInterface|(Closure(): ConnectionInterface)|null  $connection
     */
    public function __construct(
        private OrderRepository $orders,
        private InvoiceDocumentExporter $exporter,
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
    public function execute(GenerateInvoicePdfInput $input, OperationContext $ctx): GenerateInvoicePdfOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Generating invoice PDF requires an active company scope.',
        );

        $invoice = $this->orders->findInvoiceById($companyId, $input->invoiceId)
            ?? throw CommerceProblems::missing(sprintf('Commercial invoice "%s" was not found.', $input->invoiceId));

        $order = $this->orders->findById($companyId, $invoice->orderId)
            ?? throw CommerceProblems::missing(sprintf('Order "%s" for invoice "%s" was not found.', $invoice->orderId, $invoice->id));

        if ($invoice->pdfFileNodeId !== null) {
            return new GenerateInvoicePdfOutput(
                invoiceId: $invoice->id,
                orderId: $order->id,
                invoiceNumber: $invoice->invoiceNumber,
                status: $invoice->status,
                pdfFileNodeId: $invoice->pdfFileNodeId,
                renderedSynchronously: false,
            );
        }

        $db = $this->connection !== null ? ($this->connection)() : null;
        $inOpenTx = $db !== null && TransactionState::isOpen($db);
        $renderedSynchronously = false;
        $savedInvoice = $invoice;

        if (! $inOpenTx) {
            if ($db !== null) {
                ExternalIoGuard::assertOutsideTransaction($db, 'apps.files.typst_render_invoice');
            }
            $exported = $this->exporter->exportInvoicePdf($invoice, $order, $ctx->operationId->value);
            $updated = $invoice->withPdfNode($exported['file_node_id'], gmdate('Y-m-d\TH:i:s\Z'));

            $persistAndPublish = function () use ($updated, $order, $companyId, $ctx): \FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice {
                $persisted = $this->orders->saveInvoice($updated);
                $this->publishInvoiceEvents($persisted, $order, $companyId, $ctx);

                return $persisted;
            };

            $savedInvoice = $db !== null
                ? $db->transaction($persistAndPublish)
                : $persistAndPublish();
            $renderedSynchronously = true;
        } else {
            // Inside OperationPipeline Tx1: defer remote Wire Typst rendering strictly to outbox worker (S04),
            // withholding `commerce.invoice.issued.v1` and `core.finance.document_ready.v1` until `pdf_file_node_id` is stored.
            $this->publishPdfRenderRequest($invoice, $order, $companyId, $ctx);
        }

        return new GenerateInvoicePdfOutput(
            invoiceId: $savedInvoice->id,
            orderId: $order->id,
            invoiceNumber: $savedInvoice->invoiceNumber,
            status: $savedInvoice->status,
            pdfFileNodeId: $savedInvoice->pdfFileNodeId,
            renderedSynchronously: $renderedSynchronously,
        );
    }

    private function publishInvoiceEvents(
        \FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice $invoice,
        \FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder $order,
        string $companyId,
        OperationContext $ctx,
    ): void {
        if ($this->outbox === null) {
            return;
        }

        $event = new CommercialDocumentPostedEvent(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            documentKind: 'invoice',
            documentId: $invoice->id,
            documentNumber: $invoice->invoiceNumber,
            orderId: $order->id,
            quoteId: $order->quoteId,
            dealId: $order->dealId,
            shipmentTaxDate: $invoice->shipmentTaxDate,
            totalNetMinor: $invoice->totals->netMinor,
            totalVatMinor: $invoice->totals->vatMinor,
            totalGrossMinor: $invoice->totals->grossMinor,
            currency: $invoice->currency,
            pdfFileNodeId: $invoice->pdfFileNodeId,
        );

        $_r1 = $this->outbox->publishDomainEvent($event, $ctx, 'commerce.invoice.issued.v1', revision: 1);
        $_r2 = $this->outbox->publishDomainEvent($event, $ctx, CommercialDocumentPostedEvent::EVENT_TYPE, revision: 1);
    }

    private function publishPdfRenderRequest(
        \FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice $invoice,
        \FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder $order,
        string $companyId,
        OperationContext $ctx,
    ): void {
        if ($this->outbox === null) {
            return;
        }

        $event = new CommercialDocumentPostedEvent(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            documentKind: 'invoice',
            documentId: $invoice->id,
            documentNumber: $invoice->invoiceNumber,
            orderId: $order->id,
            quoteId: $order->quoteId,
            dealId: $order->dealId,
            shipmentTaxDate: $invoice->shipmentTaxDate,
            totalNetMinor: $invoice->totals->netMinor,
            totalVatMinor: $invoice->totals->vatMinor,
            totalGrossMinor: $invoice->totals->grossMinor,
            currency: $invoice->currency,
            pdfFileNodeId: null,
        );

        $_queued = $this->outbox->publishDomainEvent($event, $ctx, self::EVENT_PDF_RENDER_REQUESTED, revision: 1);
    }
}
