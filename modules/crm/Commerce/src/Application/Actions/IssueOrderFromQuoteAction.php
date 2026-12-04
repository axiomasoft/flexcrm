<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzOrderBillingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Modules\Commerce\Domain\Events\CommercialDocumentPostedEvent;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Outbox\CommerceOutboxPublisher;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class IssueOrderFromQuoteInput
{
    public function __construct(
        public string $quoteId,
        public int $expectedVersion,
        public ?string $shipmentTaxDate = null,
    ) {}
}

final readonly class IssueOrderFromQuoteOutput
{
    public function __construct(
        public string $orderId,
        public string $invoiceId,
        public string $quoteId,
        public string $orderNumber,
        public string $invoiceNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
    ) {}
}

#[Operation(
    id: 'commerce.orders.issue_from_quote',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Issue a commercial order and invoice from an approved quote (AlwaysTwoPhase HITL at1:).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/commerce/orders/from-quote', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/commerce/orders/issue-from-quote', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'commerce_issue_order_from_quote',
    description: 'Issue a commercial order and invoice from a B2B quote (AlwaysTwoPhase HITL at1:).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
)]
#[RequiresPermission(permissionKey: 'commerce.quote.convert', resourceParam: 'quoteId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class IssueOrderFromQuoteAction
{
    public function __construct(
        private QuoteRepository $quotes,
        private OrderRepository $orders,
        private CommerzOrderBillingGateway $orderBilling,
        private ?CommerceOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function execute(IssueOrderFromQuoteInput $input, OperationContext $ctx): IssueOrderFromQuoteOutput
    {
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'commerce.confirmation_required',
                detail: 'Issuing an order from a quote requires an AlwaysTwoPhase HITL ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Issuing an order requires an active company scope.',
        );

        $existingOrder = $this->orders->findByQuoteId($companyId, $input->quoteId);
        if ($existingOrder !== null) {
            $existingInvoice = $this->orders->findInvoiceByOrderId($companyId, $existingOrder->id);

            return new IssueOrderFromQuoteOutput(
                orderId: $existingOrder->id,
                invoiceId: $existingInvoice?->id ?? UuidV7::generate(),
                quoteId: $input->quoteId,
                orderNumber: $existingOrder->orderNumber,
                invoiceNumber: $existingInvoice?->invoiceNumber ?? ('INV-'.$existingOrder->orderNumber),
                status: $existingOrder->status,
                shipmentTaxDate: $existingOrder->shipmentTaxDate,
                currency: $existingOrder->currency,
                totalNetMinor: $existingOrder->totals->netMinor,
                totalVatMinor: $existingOrder->totals->vatMinor,
                totalGrossMinor: $existingOrder->totals->grossMinor,
            );
        }

        $quote = $this->quotes->findForUpdate($companyId, $input->quoteId)
            ?? throw CommerceProblems::missing(sprintf('Commercial quote "%s" was not found.', $input->quoteId));

        if ($quote->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.version_conflict',
                detail: sprintf('Quote "%s" expected version %d, found %d.', $quote->id, $input->expectedVersion, $quote->version),
            );
        }

        $taxDate = $input->shipmentTaxDate ?? $quote->shipmentTaxDate;
        $placed = $this->orderBilling->createAndPlaceOrder(
            companyId: $companyId,
            quoteId: $quote->id,
            lines: $quote->lines,
            currency: $quote->currency,
            shipmentTaxDate: $taxDate,
            dealId: $quote->dealId,
            idempotencyKey: $ctx->idempotencyKey,
        );

        $orderId = UuidV7::generate();
        $order = new CommercialOrder(
            id: $orderId,
            companyId: $companyId,
            dealId: $quote->dealId,
            quoteId: $quote->id,
            orderNumber: $placed['order_number'],
            status: $placed['status'],
            shipmentTaxDate: $taxDate,
            currency: $quote->currency,
            totals: $quote->totals,
            lines: $quote->lines,
            commerzOrderRef: $placed['commerz_order_ref'],
            version: 1,
            createdAt: gmdate('Y-m-d\TH:i:s\Z'),
        );
        $savedOrder = $this->orders->saveOrder($order);

        $invoiced = $this->orderBilling->issueInvoiceForOrder($companyId, $savedOrder->id, $taxDate);
        $invoice = new CommercialInvoice(
            id: UuidV7::generate(),
            companyId: $companyId,
            orderId: $savedOrder->id,
            invoiceNumber: $invoiced['invoice_number'],
            status: $invoiced['status'],
            shipmentTaxDate: $taxDate,
            currency: $savedOrder->currency,
            totals: $savedOrder->totals,
            issuedAt: gmdate('Y-m-d\TH:i:s\Z'),
            createdAt: gmdate('Y-m-d\TH:i:s\Z'),
        );
        $savedInvoice = $this->orders->saveInvoice($invoice);

        $convertedQuote = $quote->markConverted();
        $_savedQuote = $this->quotes->saveWithVersion($convertedQuote, $input->expectedVersion);

        if ($this->outbox !== null) {
            $docEvent = new CommercialDocumentPostedEvent(
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                documentKind: 'order',
                documentId: $savedOrder->id,
                documentNumber: $savedOrder->orderNumber,
                orderId: $savedOrder->id,
                quoteId: $quote->id,
                dealId: $quote->dealId,
                shipmentTaxDate: $taxDate,
                totalNetMinor: $savedOrder->totals->netMinor,
                totalVatMinor: $savedOrder->totals->vatMinor,
                totalGrossMinor: $savedOrder->totals->grossMinor,
                currency: $savedOrder->currency,
            );
            $_r1 = $this->outbox->publishDomainEvent($docEvent, $ctx, 'commerce.order.issued.v1', revision: 1);
            $_r2 = $this->outbox->publishDomainEvent($docEvent, $ctx, CommercialDocumentPostedEvent::EVENT_TYPE, revision: 1);
        }

        return new IssueOrderFromQuoteOutput(
            orderId: $savedOrder->id,
            invoiceId: $savedInvoice->id,
            quoteId: $quote->id,
            orderNumber: $savedOrder->orderNumber,
            invoiceNumber: $savedInvoice->invoiceNumber,
            status: $savedOrder->status,
            shipmentTaxDate: $savedOrder->shipmentTaxDate,
            currency: $savedOrder->currency,
            totalNetMinor: $savedOrder->totals->netMinor,
            totalVatMinor: $savedOrder->totals->vatMinor,
            totalGrossMinor: $savedOrder->totals->grossMinor,
        );
    }
}
