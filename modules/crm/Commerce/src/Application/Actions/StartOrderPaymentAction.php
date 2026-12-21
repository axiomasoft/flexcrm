<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\InitiatePayment;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ApplyPaymentReceiptRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Selects an allowed package payment method, persists a `commerce.payment.initiate`
 * intent with a separate operationId BEFORE calling `Payments::initiate` (S04/S05),
 * and returns a short-lived redirect URL leaving the order awaiting server confirmation.
 */
final readonly class StartOrderPaymentAction
{
    public function __construct(
        private ApplyPaymentReceiptRepository $repository,
        private SimulatedPaymentGateway $gateway,
        private Payments $payments,
    ) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $payload = $request->isJson() ? $request->json()->all() : $request->request->all();
        $key = $request->header('Idempotency-Key');

        return new JsonResponse($this->execute($id, $payload, is_string($key) && $key !== '' ? $key : null), 201);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function execute(string $orderId, array $payload, ?string $idempotencyKey = null): array
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($payload);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }

        $orderId = strtolower(trim($orderId));
        $storeId = strtolower(trim((string) ($payload['storeId'] ?? '')));
        $amountMinor = $payload['amountMinor'] ?? null;
        $currency = strtoupper(trim((string) ($payload['currency'] ?? '')));
        $method = strtolower(trim((string) ($payload['method'] ?? 'card')));
        $deliveryMethod = isset($payload['deliveryMethod']) ? strtolower(trim((string) $payload['deliveryMethod'])) : null;

        if ($orderId === '' || $storeId === '' || ! is_int($amountMinor) || $amountMinor <= 0 || strlen($currency) !== 3) {
            throw CommerceProblems::invalid();
        }

        $allowed = $this->gateway->allowedMethodsFor($amountMinor, $currency, $storeId, $deliveryMethod);
        if (! in_array($method, $allowed, true)) {
            throw CommerceProblems::fromCode('commerce.payment_method_not_allowed', 422);
        }

        $scope = $this->repository->scope();
        if ($scope->scopeId === null || $scope->actorId === null) {
            throw CommerceProblems::denied();
        }

        $idemKey = $idempotencyKey ?? 'pay-init:v1:'.hash('sha256', sprintf(
            '%s:%s:%s:%d:%s:%s',
            strtolower($scope->accountId),
            strtolower($scope->scopeId),
            $orderId,
            $amountMinor,
            $currency,
            $method,
        ));

        $sim = $this->gateway->initiate($orderId, $storeId, $amountMinor, $currency, $method, $idemKey);

        $canonicalInput = [
            'orderId' => $orderId,
            'storeId' => $storeId,
            'amountMinor' => $amountMinor,
            'currency' => $currency,
            'method' => $method,
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
        ];

        $snapshot = [
            'orderId' => $orderId,
            'storeId' => $storeId,
            'amountMinor' => $amountMinor,
            'currency' => $currency,
            'method' => $method,
            'gateway' => SimulatedPaymentGateway::GATEWAY_CODE,
            'attemptId' => $sim['attemptId'],
            'externalPaymentId' => $sim['externalPaymentId'],
            'paymentReference' => $sim['paymentReference'],
            'actionUrl' => $sim['actionUrl'],
            'expiresAt' => $sim['expiresAt'],
        ];

        // Persist durable intent BEFORE calling Commerz Payments::initiate (S05).
        $enqueued = $this->repository->enqueuePaymentInitiate($orderId, $idemKey, $canonicalInput, $snapshot);

        $payment = $this->payments->initiate(new InitiatePayment(
            order: OrderId::fromString($orderId),
            gateway: SimulatedPaymentGateway::GATEWAY_CODE,
            amount: Money::ofMinor($amountMinor, $currency),
            meta: [
                'operationId' => (string) $enqueued['operation_id'],
                'attemptId' => $sim['attemptId'],
                'storeId' => $storeId,
                'method' => $method,
                'actionUrl' => $sim['actionUrl'],
                'expiresAt' => $sim['expiresAt'],
            ],
            idempotencyKey: IdempotencyKey::of($idemKey),
        ));

        return [
            'operationId' => (string) $enqueued['operation_id'],
            'orderId' => $orderId,
            'storeId' => $storeId,
            'paymentId' => $payment->id->value,
            'attemptId' => $sim['attemptId'],
            'paymentReference' => $sim['paymentReference'],
            'externalPaymentId' => $sim['externalPaymentId'],
            'method' => $method,
            'paymentStatus' => $payment->status->value,
            'actionUrl' => $sim['actionUrl'],
            'expiresAt' => $sim['expiresAt'],
            'awaitingServerConfirmation' => true,
        ];
    }
}
