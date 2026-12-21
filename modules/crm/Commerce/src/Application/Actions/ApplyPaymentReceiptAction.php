<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use Commerz\Money\Money;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\RecordPaymentEvent;
use Commerz\Sales\Payments\Enums\PaymentEventType;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\RecordRefundEvent;
use DateTimeImmutable;
use FlexCrm\Modules\Commerce\Application\Dtos\ApplyPaymentReceiptInput;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ApplyPaymentReceiptRepository;

/**
 * Applies a signed payment or refund receipt callback from the payment simulator.
 *
 * - Verifies dedicated principal, store, order, attempt/refund reference, currency, and amount.
 * - Distinguishes `payment` vs `refund`; for `refund` requires saved `refundReference` or `externalRefundId`.
 * - Late payment confirmation when stock reservation was released opens reconciliation instead of shipping.
 * - Duplicate callbacks, foreign orders, or amount/currency mismatches never produce a second payment.
 */
final readonly class ApplyPaymentReceiptAction
{
    public function __construct(
        private ApplyPaymentReceiptRepository $repository,
        private Payments $payments,
        private Refunds $refunds,
    ) {}

    /**
     * @param array{reservationReleased?: bool} $options
     * @return array<string, mixed>
     */
    public function execute(ApplyPaymentReceiptInput $input, array $options = []): array
    {
        if ($input->principal !== SimulatedPaymentGateway::CALLBACK_PRINCIPAL) {
            throw CommerceProblems::denied();
        }

        if ($input->receiptKind === 'payment') {
            return $this->applyPayment($input, (bool) ($options['reservationReleased'] ?? false));
        }

        return $this->applyRefund($input);
    }

    /**
     * @return array<string, mixed>
     */
    private function applyPayment(ApplyPaymentReceiptInput $input, bool $reservationReleased): array
    {
        $intent = $this->repository->findPaymentIntentScoped(
            orderId: $input->orderId,
            attemptId: $input->attemptId,
            paymentReference: $input->paymentReference,
            externalPaymentId: $input->externalPaymentId,
        );

        if ($intent === null) {
            throw CommerceProblems::fromCode('commerce.payment_attempt_not_found', 404);
        }

        $saved = $intent['payload'];
        $this->assertMatches($saved, $input->orderId, $input->storeId, $input->currency, $input->amountMinor, $input->gateway);

        $eventType = PaymentEventType::from($input->eventType);
        $occurredAt = $input->occurredAt !== null ? new DateTimeImmutable($input->occurredAt) : new DateTimeImmutable();

        $result = $this->payments->recordEvent(new RecordPaymentEvent(
            gateway: $input->gateway,
            externalEventId: $input->externalEventId,
            type: $eventType,
            paymentReference: $input->paymentReference ?? ($saved['paymentReference'] ?? null),
            externalPaymentId: $input->externalPaymentId ?? ($saved['externalPaymentId'] ?? null),
            amount: Money::ofMinor($input->amountMinor, $input->currency),
            occurredAt: $occurredAt,
            payload: $input->rawPayload,
        ));

        $needsReconciliation = $reservationReleased && $eventType === PaymentEventType::Captured;

        return [
            'receiptKind' => 'payment',
            'operationId' => $intent['operation_id'],
            'orderId' => $input->orderId,
            'paymentId' => $result->payment->value,
            'duplicate' => $result->duplicate,
            'outcome' => $result->outcome->value,
            'paymentStatus' => $result->status->value,
            'stockStatus' => $needsReconciliation ? 'reconciliation_required' : 'reserved',
            'fulfillmentAllowed' => ! $needsReconciliation && $eventType === PaymentEventType::Captured,
            'needsReconciliation' => $needsReconciliation,
            'salesStageMutated' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyRefund(ApplyPaymentReceiptInput $input): array
    {
        $intent = $this->repository->findRefundIntentScoped(
            orderId: $input->orderId,
            refundId: $input->refundId,
            refundReference: $input->refundReference,
            externalRefundId: $input->externalRefundId,
        );

        if ($intent === null) {
            throw CommerceProblems::fromCode('commerce.refund_intent_not_found', 404);
        }

        $saved = $intent['payload'];
        $this->assertMatches($saved, $input->orderId, $input->storeId, $input->currency, $input->amountMinor, $input->gateway);

        if ($input->paymentId !== null && isset($saved['paymentId']) && strtolower((string) $saved['paymentId']) !== $input->paymentId) {
            throw CommerceProblems::conflict();
        }

        $occurredAt = $input->occurredAt !== null ? new DateTimeImmutable($input->occurredAt) : new DateTimeImmutable();

        $result = $this->refunds->recordEvent(new RecordRefundEvent(
            gateway: $input->gateway,
            externalEventId: $input->externalEventId,
            succeeded: $input->eventType === 'succeeded',
            refundReference: $input->refundReference ?? ($saved['refundReference'] ?? null),
            externalRefundId: $input->externalRefundId ?? ($saved['externalRefundId'] ?? null),
            occurredAt: $occurredAt,
            payload: $input->rawPayload,
        ));

        return [
            'receiptKind' => 'refund',
            'operationId' => $intent['operation_id'],
            'orderId' => $input->orderId,
            'refundId' => $result->refund->value,
            'duplicate' => $result->duplicate,
            'outcome' => $result->outcome->value,
            'refundStatus' => $result->status->value,
            'salesStageMutated' => false,
        ];
    }

    /**
     * @param array<string, mixed> $saved
     */
    private function assertMatches(
        array $saved,
        string $orderId,
        string $storeId,
        string $currency,
        int $amountMinor,
        string $gateway,
    ): void {
        if (
            strtolower((string) ($saved['orderId'] ?? '')) !== $orderId
            || strtolower((string) ($saved['storeId'] ?? '')) !== $storeId
            || strtoupper((string) ($saved['currency'] ?? '')) !== $currency
            || (int) ($saved['amountMinor'] ?? -1) !== $amountMinor
            || (string) ($saved['gateway'] ?? '') !== $gateway
        ) {
            throw CommerceProblems::conflict();
        }
    }
}
