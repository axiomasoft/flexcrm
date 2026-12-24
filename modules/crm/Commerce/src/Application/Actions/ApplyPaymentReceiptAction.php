<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexCrm\Modules\Commerce\Infrastructure\Payment\PaymentAdapter;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\RefundAdapter;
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
        private PaymentAdapter $payments,
        private RefundAdapter $refunds,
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

        $result = $this->payments->record($input, $saved);
        $needsReconciliation = $reservationReleased && $result['captured'];

        return [
            'receiptKind' => 'payment',
            'operationId' => $intent['operation_id'],
            'orderId' => $input->orderId,
            'paymentId' => $result['id'],
            'duplicate' => $result['duplicate'],
            'outcome' => $result['outcome'],
            'paymentStatus' => $result['status'],
            'stockStatus' => $needsReconciliation ? 'reconciliation_required' : 'reserved',
            'fulfillmentAllowed' => ! $needsReconciliation && $result['captured'],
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

        $result = $this->refunds->record($input, $saved);

        return [
            'receiptKind' => 'refund',
            'operationId' => $intent['operation_id'],
            'orderId' => $input->orderId,
            'refundId' => $result['id'],
            'duplicate' => $result['duplicate'],
            'outcome' => $result['outcome'],
            'refundStatus' => $result['status'],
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
