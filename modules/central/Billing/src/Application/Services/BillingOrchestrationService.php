<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\TariffPriceCalculator;
use FlexCrm\Modules\Billing\Domain\Contracts\InvoiceRepository;
use FlexCrm\Modules\Billing\Domain\Events\SubledgerJournalReadyV1;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteLine;

/**
 * Coordinates the Control Plane tariff checkout, settlement, mid-cycle addon dunning rollback,
 * `SubledgerJournalReadyV1` Outbox publication, and pre-PSP refund freeze guards
 * (`ADR-N22`, `ADR-N24`, `ADR-N33`, `S04`, `S05`, `S06`).
 */
final readonly class BillingOrchestrationService
{
    /**
     * @param ?Closure(SubledgerJournalReadyV1): void $subledgerPublisher Transactional outbox sink (`SubledgerToAiFinaOutboxPublisher`)
     * @param ?Closure(string, string, string): bool $addonDunningRollback Closes ONLY the overdue mid-cycle addon revision (`accountId, slotKey, revisionId`)
     * @param ?Closure(string, string, string): bool $tarifflerFreezeVerifier Verifies active `trf_grant_freezes` row (`accountId, grantId, refundCommandId`)
     * @param ?Closure(string, int): bool $controLlmBalanceVerifier Verifies unconsumed AI credit balance (`accountId, requiredCreditsMinor`)
     * @param ?Closure(string, int, string, string): array<string, mixed> $fiscalRefundIssuer Idempotent issuer (invoiceId, grossMinor, refundCommandId, accountId)
     * @param ?Closure(string, int, string, string): void $aiCreditsPackGranter Credits `pack:ai_credits_1m` on settlement (`accountId, packQty, operationId, invoiceId`)
     */
    public function __construct(
        private TariffPriceCalculator $calculator,
        private MultiSellerOrderSplitterService $splitter,
        private InvoiceRepository $invoices,
        private ?Closure $subledgerPublisher = null,
        private ?Closure $addonDunningRollback = null,
        private ?Closure $tarifflerFreezeVerifier = null,
        private ?Closure $controLlmBalanceVerifier = null,
        private ?Closure $fiscalRefundIssuer = null,
        private ?Closure $aiCreditsPackGranter = null,
    ) {}

    /**
     * Atomically consumes a 15-minute locked quote, creates the Control Plane AR invoice,
     * splits Multi-Seller OrderGroups, and publishes `SubledgerJournalReadyV1` in the same `Tx1`.
     *
     * @return array{
     *     consumed_quote: array<string, mixed>,
     *     invoice: array<string, mixed>,
     *     order_groups: list<array<string, mixed>>,
     *     subledger_event: SubledgerJournalReadyV1
     * }
     */
    #[\NoDiscard]
    public function checkoutAndSettleLockedQuote(
        TariffQuoteBreakdown $breakdown,
        string $quoteId,
        string $expectedJcsHash,
        ?string $currentBaseRevisionId,
        string $operationId,
        string $sellerRef = 'flexcrm',
        string $environment = 'live',
        string $buyerKind = 'b2b',
        string $paymentMethod = 'bank_wire',
        ?string $slotKey = null,
        ?string $assignmentRevisionId = null,
        ?DateTimeImmutable $now = null,
    ): array {
        if (!hash_equals($expectedJcsHash, $breakdown->quoteJcsHash)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.pricing_quote_expired_or_stale',
                detail: 'The recalculated quote differs from the accepted price. Request a new quote.',
                httpStatusOverride: 409,
            );
        }

        $effectiveNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $invoiceId = UuidV7::generate();

        $consumedQuote = $this->calculator->consumeLockedQuote(
            accountId: $breakdown->accountId,
            quoteId: $quoteId,
            expectedJcsHash: $expectedJcsHash,
            currentBaseRevisionId: $currentBaseRevisionId,
            consumedInvoiceId: $invoiceId,
            now: $effectiveNow,
        );

        $orderGroups = $this->splitter->split($breakdown);

        $linesPayload = [];
        foreach ($breakdown->lines as $line) {
            $linesPayload[] = $line->toCanonicalArray();
        }

        $invoice = $this->invoices->createInvoice([
            'id' => $invoiceId,
            'account_id' => $breakdown->accountId,
            'seller_ref' => $sellerRef,
            'environment' => $environment,
            'quote_id' => $quoteId,
            'slot_key' => $slotKey,
            'assignment_revision_id' => $assignmentRevisionId,
            'currency' => $breakdown->currency,
            'status' => 'settled',
            'buyer_kind' => $buyerKind,
            'payment_method' => $paymentMethod,
            'total_net_minor' => $breakdown->totalNet->toInt(),
            'total_vat_minor' => $breakdown->totalVat->toInt(),
            'total_gross_minor' => $breakdown->totalGross->toInt(),
            'lines_json' => $linesPayload,
            'due_at' => $effectiveNow->format('Y-m-d\TH:i:s\Z'),
            'settled_at' => $effectiveNow->format('Y-m-d\TH:i:s\Z'),
            'voided_at' => null,
        ]);

        // Credit `pack:ai_credits_1m` in ControLLM when present
        foreach ($breakdown->lines as $line) {
            if ($line->revenueRecognition === TariffQuoteLine::RECOGNITION_UPON_CONSUMPTION
                && str_starts_with($line->slotKey, 'pack:ai_credits_')
                && $line->quantity > 0
                && $this->aiCreditsPackGranter !== null) {
                ($this->aiCreditsPackGranter)($breakdown->accountId, $line->quantity, $operationId, $invoiceId);
            }
        }

        $subledgerEvent = $this->buildSubledgerEvent(
            breakdown: $breakdown,
            invoiceId: $invoiceId,
            operationId: $operationId,
            sellerRef: $sellerRef,
            environment: $environment,
            occurredAt: $effectiveNow,
        );

        if ($this->subledgerPublisher !== null) {
            ($this->subledgerPublisher)($subledgerEvent);
        }

        return [
            'consumed_quote' => $consumedQuote,
            'invoice' => $invoice,
            'order_groups' => $orderGroups,
            'subledger_event' => $subledgerEvent,
        ];
    }

    /**
     * Handles B2B dunning overdue on a mid-cycle addon invoice:
     * marks the invoice overdue and rolls back ONLY that addon's revision in `trf_assignment_revisions`,
     * leaving `plan:base` and other active assignments intact.
     *
     * @return array{invoice: array<string, mixed>, rolled_back: bool}
     */
    #[\NoDiscard]
    public function handleOverdueMidCycleAddonInvoice(
        string $accountId,
        string $invoiceId,
        string $addonSlotKey,
        string $addonRevisionId,
        ?DateTimeImmutable $overdueAt = null,
    ): array {
        if ($addonSlotKey === 'plan:base' || $addonSlotKey === 'plan') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.base_plan_not_addon_rollback_target',
                detail: 'Mid-cycle addon dunning rollback must never target plan:base.',
                context: ['slot_key' => $addonSlotKey],
                httpStatusOverride: 422,
            );
        }

        $now = ($overdueAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $invoice = $this->invoices->markOverdue($accountId, $invoiceId, $now);

        $rolledBack = false;
        if ($this->addonDunningRollback !== null) {
            $rolledBack = ($this->addonDunningRollback)($accountId, $addonSlotKey, $addonRevisionId);
        }

        return [
            'invoice' => $invoice,
            'rolled_back' => $rolledBack,
        ];
    }

    /**
     * Issues a `Возврат прихода` fiscal receipt & УКД 5.02 strictly AFTER verifying:
     * 1. Active `frozen` grant freeze in `entitlements.trf_grant_freezes` (`Tariffler`).
     * 2. Sufficient unconsumed AI credit balance in `ControLLM` (when refunding AI credits).
     *
     * Throws `409 billing.refund_preconditions_unmet` if either precondition is not satisfied.
     *
     * @return array{account_id: string, invoice_id: string, refund_command_id: string, refund_gross_minor: int, receipt_stage: string, edo_document: string, status: string}
     */
    #[\NoDiscard]
    public function issueRefundWithFreeze(
        string $accountId,
        string $invoiceId,
        string $grantId,
        string $refundCommandId,
        int $refundGrossMinor,
        int $refundAiCreditsMinor = 0,
    ): array {
        if ($refundGrossMinor <= 0 || $refundAiCreditsMinor < 0 || trim($refundCommandId) === ''
            || trim($accountId) === '' || trim($invoiceId) === '' || trim($grantId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.invalid_refund',
                detail: 'A refund requires account, invoice, grant and command IDs, a positive amount and non-negative credits.',
            );
        }

        $freezeVerified = $this->tarifflerFreezeVerifier !== null
            && ($this->tarifflerFreezeVerifier)($accountId, $grantId, $refundCommandId) === true;

        if (!$freezeVerified) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.refund_preconditions_unmet',
                detail: 'Cannot issue KKT refund receipt before freezing the Tariffler grant in trf_grant_freezes.',
                context: [
                    'account_id' => $accountId,
                    'grant_id' => $grantId,
                    'missing_precondition' => 'tariffler_grant_freeze',
                ],
                httpStatusOverride: 409,
            );
        }

        if ($refundAiCreditsMinor > 0) {
            $creditsVerified = $this->controLlmBalanceVerifier !== null
                && ($this->controLlmBalanceVerifier)($accountId, $refundAiCreditsMinor) === true;

            if (!$creditsVerified) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'billing.refund_preconditions_unmet',
                    detail: 'Cannot issue KKT refund receipt when ControLLM unconsumed AI credit balance is below the refunded pack amount.',
                    context: [
                        'account_id' => $accountId,
                        'required_credits_minor' => $refundAiCreditsMinor,
                        'missing_precondition' => 'controllm_unconsumed_balance',
                    ],
                    httpStatusOverride: 409,
                );
            }
        }

        if ($this->fiscalRefundIssuer === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'billing.refund_issuer_unavailable',
                detail: 'The fiscal refund issuer is unavailable.',
            );
        }

        $result = ($this->fiscalRefundIssuer)($invoiceId, $refundGrossMinor, $refundCommandId, $accountId);
        if (!is_array($result)
            || ($result['account_id'] ?? null) !== $accountId
            || ($result['invoice_id'] ?? null) !== $invoiceId
            || ($result['refund_command_id'] ?? null) !== $refundCommandId
            || ($result['refund_gross_minor'] ?? null) !== $refundGrossMinor
            || ($result['receipt_stage'] ?? null) !== 'refund'
            || ($result['edo_document'] ?? null) !== 'ukd_502'
            || ($result['status'] ?? null) !== 'issued') {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'billing.refund_unconfirmed',
                detail: 'Reconcile the fiscal refund by command ID before retrying.',
                retryable: false,
            );
        }

        return $result;
    }

    private function buildSubledgerEvent(
        TariffQuoteBreakdown $breakdown,
        string $invoiceId,
        string $operationId,
        string $sellerRef,
        string $environment,
        DateTimeImmutable $occurredAt,
    ): SubledgerJournalReadyV1 {
        $ratableLines = [];
        $uponConsumptionLines = [];

        foreach ($breakdown->lines as $line) {
            $entry = [
                'line_key' => $line->lineKey,
                'slot_key' => $line->slotKey,
                'revenue_recognition' => $line->revenueRecognition,
                'tax_category' => $line->taxCategory,
                'tax_regime' => $line->taxRegime->value,
                'vat_rate_percent' => $line->taxRegime->vatRatePercent(),
                'net_minor' => $line->net->toInt(),
                'vat_minor' => $line->vat->toInt(),
                'gross_minor' => $line->gross->toInt(),
                'seller_ref' => $line->sellerRef,
            ];

            if ($line->revenueRecognition === TariffQuoteLine::RECOGNITION_UPON_CONSUMPTION) {
                $uponConsumptionLines[] = $entry;
            } else {
                $ratableLines[] = $entry;
            }
        }

        $docType = $breakdown->closingDocumentKind === TariffQuoteBreakdown::DOCUMENT_UKD_502
            ? 'ukd_502'
            : ($breakdown->totalVat->isPositive() ? 'upd_503_status_1' : 'upd_503_status_2');

        return new SubledgerJournalReadyV1(
            eventId: UuidV7::generate(),
            accountId: $breakdown->accountId,
            sellerRef: $sellerRef,
            environment: $environment,
            invoiceId: $invoiceId,
            operationId: $operationId,
            currency: $breakdown->currency,
            totalNetMinor: $breakdown->totalNet->toInt(),
            totalVatMinor: $breakdown->totalVat->toInt(),
            totalGrossMinor: $breakdown->totalGross->toInt(),
            ratableOverPeriodLines: $ratableLines,
            uponConsumptionLines: $uponConsumptionLines,
            documentType: $docType,
            occurredAt: $occurredAt,
        );
    }
}
