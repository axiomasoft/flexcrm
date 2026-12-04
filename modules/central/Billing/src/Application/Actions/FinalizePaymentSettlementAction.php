<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\TariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\BillingOrchestrationService;
use FlexCrm\Modules\Billing\Domain\Contracts\PricingQuoteRepository;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class FinalizePaymentSettlementInput
{
    public function __construct(
        public string $quoteId,
        public string $expectedJcsHash,
        public ?string $currentBaseRevisionId = null,
        public string $sellerRef = 'flexcrm',
        public string $environment = 'live',
        public string $buyerKind = 'b2b',
        public string $paymentMethod = 'bank_wire',
        public ?string $slotKey = null,
        public ?string $assignmentRevisionId = null,
    ) {}
}

final readonly class FinalizePaymentSettlementOutput
{
    public function __construct(
        public string $invoiceId,
        public string $quoteId,
        public string $status,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public int $orderGroupCount,
        public string $subledgerEventType,
    ) {}
}

#[Operation(
    id: 'billing.settlement.finalize_payment',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Internal Billium orchestrator action to consume a locked quote, settle AR invoice, and emit SubledgerJournalReadyV1.',
)]
#[RequiresPermission('billing.settlement.manage')]
final readonly class FinalizePaymentSettlementAction
{
    public function __construct(
        private BillingOrchestrationService $orchestration,
        private PricingQuoteRepository $quotes,
        private TariffPriceCalculator $calculator,
    ) {}

    #[\NoDiscard]
    public function execute(FinalizePaymentSettlementInput $in, OperationContext $ctx): FinalizePaymentSettlementOutput
    {
        $accountId = $ctx->accountId->value;
        $quoteRecord = $this->quotes->findById($accountId, $in->quoteId);
        if ($quoteRecord === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'billing.pricing_quote_not_found',
                detail: sprintf('Locked pricing quote "%s" was not found.', $in->quoteId),
                context: ['quote_id' => $in->quoteId],
            );
        }

        $requestPayload = $quoteRecord['request_payload'];
        $requestPayload['account_id'] = $accountId;
        $requestPayload['lock_quote'] = false;

        $breakdown = $this->calculator->calculate($requestPayload);
        if (!$breakdown instanceof TariffQuoteBreakdown) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'billing.unexpected_quote_result',
                detail: 'TariffPriceCalculator returned an unexpected breakdown type during settlement.',
            );
        }

        $settled = $this->orchestration->checkoutAndSettleLockedQuote(
            breakdown: $breakdown,
            quoteId: $in->quoteId,
            expectedJcsHash: $in->expectedJcsHash,
            currentBaseRevisionId: $in->currentBaseRevisionId,
            operationId: $ctx->operationId->value,
            sellerRef: $in->sellerRef,
            environment: $in->environment,
            buyerKind: $in->buyerKind,
            paymentMethod: $in->paymentMethod,
            slotKey: $in->slotKey,
            assignmentRevisionId: $in->assignmentRevisionId,
        );

        $invoice = $settled['invoice'];

        return new FinalizePaymentSettlementOutput(
            invoiceId: (string) $invoice['id'],
            quoteId: $in->quoteId,
            status: (string) ($invoice['status'] ?? 'settled'),
            totalNetMinor: (int) ($invoice['total_net_minor'] ?? 0),
            totalVatMinor: (int) ($invoice['total_vat_minor'] ?? 0),
            totalGrossMinor: (int) ($invoice['total_gross_minor'] ?? 0),
            orderGroupCount: count($settled['order_groups']),
            subledgerEventType: 'billing.subledger.journal_ready.v1',
        );
    }
}
