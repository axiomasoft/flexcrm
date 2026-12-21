<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ApplyPaymentReceiptRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reads an order payment attempt, returning its short-lived redirect link
 * and separate statuses for goods, money, and stock (browser return always
 * keeps awaitingServerConfirmation=true until signed callback confirms).
 */
final readonly class ReadOrderPaymentAttemptQuery
{
    public function __construct(
        private ApplyPaymentReceiptRepository $repository,
    ) {}

    public function __invoke(Request $request, string $id, string $attemptId): JsonResponse
    {
        return new JsonResponse($this->execute($id, $attemptId), 200);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(string $orderId, string $attemptId): array
    {
        $intent = $this->repository->findPaymentIntentScoped(
            orderId: strtolower($orderId),
            attemptId: strtolower($attemptId),
        );
        if ($intent === null) {
            throw CommerceProblems::fromCode('commerce.payment_attempt_not_found', 404);
        }

        $payload = $intent['payload'];
        $state = $intent['state'];
        $confirmed = $state === 'succeeded';

        return [
            'operationId' => $intent['operation_id'],
            'orderId' => strtolower($orderId),
            'attemptId' => strtolower($attemptId),
            'paymentReference' => $payload['paymentReference'] ?? null,
            'externalPaymentId' => $payload['externalPaymentId'] ?? null,
            'actionUrl' => $confirmed ? null : ($payload['actionUrl'] ?? null),
            'expiresAt' => $payload['expiresAt'] ?? null,
            'amountMinor' => (int) ($payload['amountMinor'] ?? 0),
            'currency' => (string) ($payload['currency'] ?? ''),
            'paymentStatus' => $confirmed ? 'captured' : 'requires_action',
            'goodsStatus' => 'awaiting_fulfillment',
            'stockStatus' => 'reserved',
            'awaitingServerConfirmation' => ! $confirmed,
        ];
    }
}
