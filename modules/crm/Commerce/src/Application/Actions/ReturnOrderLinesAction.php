<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Payments\Data\PaymentId;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\IssueRefund;
use Commerz\Sales\Returns\Data\ReturnId;
use FlexCrm\Modules\Commerce\Application\Dtos\ReturnOrderLinesInput;
use FlexCrm\Modules\Commerce\Application\Services\OrderReturnCoordinator;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReturnOrderLinesRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authorizes a return request, enforces open-return quantity and paid-amount limits,
 * delegates physical return creation to OrderReturnCoordinator (F7.3), and optionally
 * enqueues a separate `commerce.payment.refund` intent for OrderPaymentWorker.
 */
final readonly class ReturnOrderLinesAction
{
    public function __construct(
        private OrderReturnCoordinator $coordinator,
        private ReturnOrderLinesRepository $repository,
        private ?Refunds $refunds = null,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $payload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $key = $request->header('Idempotency-Key');
        $input = ReturnOrderLinesInput::fromArray($id, $payload, is_string($key) && $key !== '' ? $key : null);

        return new JsonResponse($this->execute($input), 201);
    }

    /**
     * @param array<string, int> $shippedByLine orderLineId => shipped quantity
     * @param int|null $paidAmountMinor total captured payment minor units
     * @param string|null $storeId store UUID for refund intent verification
     * @return array<string, mixed>
     */
    public function execute(
        ReturnOrderLinesInput $input,
        array $shippedByLine = [],
        ?int $paidAmountMinor = null,
        ?string $storeId = null,
    ): array {
        // 1. Check open returns so concurrent partial returns never exceed shipped quantity.
        if ($shippedByLine !== []) {
            $openByLine = $this->repository->openReturnedQuantitiesByLine($input->orderId);
            foreach ($input->lines as $line) {
                $lineId = $line['orderLineId'];
                $shipped = $shippedByLine[$lineId] ?? 0;
                $alreadyOpen = $openByLine[$lineId] ?? 0;
                if ($alreadyOpen + $line['quantity'] > $shipped) {
                    throw CommerceProblems::fromCode('commerce.return_quantity_exceeded', 409);
                }
            }
        }

        // 2. Check open monetary refund intents so concurrent partial refunds never exceed paid amount.
        if ($input->refundAmountMinor !== null && $paidAmountMinor !== null) {
            $openRefunded = $this->repository->openRefundAmountMinor($input->orderId);
            if ($openRefunded + $input->refundAmountMinor > $paidAmountMinor) {
                throw CommerceProblems::fromCode('commerce.refund_amount_exceeded', 409);
            }
        }

        // 3. Delegate physical return request to OrderReturnCoordinator (F7.3).
        $returnResult = $this->coordinator->request(
            orderId: $input->orderId,
            returnRequestRef: $input->returnRequestRef,
            lines: $input->lines,
            clientKey: $input->clientKey,
        );
        if (! $returnResult['replayed']) {
            $this->repository->recordRequestedReturn($input->orderId, $input->lines);
        }

        // 4. Optionally enqueue a separate `commerce.payment.refund` intent (S05).
        $refundResult = null;
        if ($input->refundAmountMinor !== null && $input->currency !== null) {
            $scope = $this->repository->scope();
            $refundIdemKey = 'refund:v1:'.hash('sha256', sprintf(
                '%s:%s:%s:%s',
                strtolower($scope->accountId),
                strtolower((string) $scope->scopeId),
                $input->orderId,
                $input->returnRequestRef,
            ));

            $refundReference = 'REF-'.strtoupper(substr(hash('sha256', $refundIdemKey), 0, 12));
            $externalRefundId = 'sim_ref_'.substr(hash('sha256', $refundIdemKey), 0, 20);

            $canonical = [
                'orderId' => $input->orderId,
                'returnRequestRef' => $input->returnRequestRef,
                'returnId' => $returnResult['returnId'],
                'paymentId' => $input->paymentId,
                'amountMinor' => $input->refundAmountMinor,
                'currency' => $input->currency,
            ];
            $snapshot = $canonical + [
                'storeId' => $storeId !== null ? strtolower($storeId) : null,
                'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
                'refundReference' => $refundReference,
                'externalRefundId' => $externalRefundId,
            ];

            $enqueuedRefund = $this->repository->enqueueRefundIntent(
                orderId: $input->orderId,
                idempotencyKey: $refundIdemKey,
                canonicalInput: $canonical,
                snapshot: $snapshot,
            );

            $issuedRefundId = null;
            $refundStatus = 'pending';
            if ($this->refunds !== null) {
                $issued = $this->refunds->issue(new IssueRefund(
                    order: OrderId::fromString($input->orderId),
                    amount: Money::ofMinor($input->refundAmountMinor, $input->currency),
                    payment: $input->paymentId !== null ? PaymentId::fromString($input->paymentId) : null,
                    return: $returnResult['returnId'] !== null ? ReturnId::fromString($returnResult['returnId']) : null,
                    reason: $input->lines[0]['reason'] !== '' ? $input->lines[0]['reason'] : 'order_return',
                    idempotencyKey: IdempotencyKey::of($refundIdemKey),
                ));
                $issuedRefundId = $issued->id->value;
                $refundStatus = $issued->status->value;
            }

            $refundResult = [
                'operationId' => (string) $enqueuedRefund['operation_id'],
                'refundId' => $issuedRefundId,
                'refundReference' => $refundReference,
                'externalRefundId' => $externalRefundId,
                'amountMinor' => $input->refundAmountMinor,
                'currency' => $input->currency,
                'refundStatus' => $refundStatus,
            ];
        }

        return [
            'return' => $returnResult,
            'refund' => $refundResult,
            'goodsStatus' => 'return_requested',
            'moneyStatus' => $refundResult !== null ? $refundResult['refundStatus'] : 'unchanged',
            'stockStatus' => 'awaiting_receipt',
        ];
    }
}
