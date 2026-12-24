<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use App\Operations\CrmOperationIntentRepository;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\OrderPaymentWorker;

/**
 * Tracks open return intents and monetary refund intents for an order
 * via `crm.enqueue_operation_intent_v1` so concurrent partial returns
 * never exceed shipped quantity or paid amount.
 */
final class ReturnOrderLinesRepository
{
    /** @var array<string, array<string, int>> orderId => [orderLineId => qty] */
    private array $returnedQuantities = [];

    /** @var array<string, int> orderId => minor units */
    private array $refundedAmounts = [];

    public function __construct(
        private readonly ScopedDatabasePort $db,
        private readonly CrmOperationIntentRepository $intents,
    ) {}

    public function scope(): ScopeContext
    {
        return $this->db->scope();
    }

    private function orderKey(string $id): string
    {
        $scope = $this->scope();

        return implode(':', [$scope->accountId, $scope->incarnation, $scope->binding?->recoveryGeneration,
            $scope->scopeId, strtolower($id)]);
    }

    /**
     * Returns total quantity already requested/received in open or succeeded return intents per orderLineId.
     *
     * @return array<string, int> orderLineId (lowercase) => quantity
     */
    public function openReturnedQuantitiesByLine(string $orderId): array
    {
        return $this->returnedQuantities[$this->orderKey($orderId)] ?? [];
    }

    /**
     * Records a requested return's line quantities after OrderReturnCoordinator::request succeeds.
     *
     * @param list<array{orderLineId: string, quantity: int, reason: string}> $lines
     */
    public function recordRequestedReturn(string $orderId, array $lines): void
    {
        $orderKey = $this->orderKey($orderId);
        foreach ($lines as $line) {
            $lineKey = strtolower($line['orderLineId']);
            $this->returnedQuantities[$orderKey][$lineKey] = ($this->returnedQuantities[$orderKey][$lineKey] ?? 0) + $line['quantity'];
        }
    }

    /**
     * Returns total minor units already requested/succeeded in refund intents for this order.
     */
    public function openRefundAmountMinor(string $orderId): int
    {
        return $this->refundedAmounts[$this->orderKey($orderId)] ?? 0;
    }

    /**
     * Enqueues a `commerce.payment.refund` intent with a separate operationId.
     *
     * @param array<string, mixed> $canonicalInput
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function enqueueRefundIntent(
        string $orderId,
        string $idempotencyKey,
        array $canonicalInput,
        array $snapshot,
    ): array {
        $handler = new OrderPaymentWorker(OrderPaymentWorker::KIND_REFUND);
        $enqueued = $this->intents->enqueue($handler, $orderId, $idempotencyKey, $canonicalInput, $snapshot);

        $orderKey = $this->orderKey($orderId);
        $amount = (int) ($snapshot['amountMinor'] ?? 0);
        if ($amount > 0) {
            $this->refundedAmounts[$orderKey] = ($this->refundedAmounts[$orderKey] ?? 0) + $amount;
        }

        return $enqueued;
    }
}
