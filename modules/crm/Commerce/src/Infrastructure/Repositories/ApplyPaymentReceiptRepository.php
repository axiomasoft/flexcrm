<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use App\Operations\CrmOperationIntentRepository;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\OrderPaymentWorker;

/**
 * Persistence boundary for payment initiation, signed receipt verification,
 * and refund intent lookup via `crm.enqueue_operation_intent_v1` / `crm.read_operation_intent_v1`
 * (without direct table access to `crm.operation_intents` or Commerz tables).
 */
final class ApplyPaymentReceiptRepository
{
    /** @var array<string, array<string, mixed>> operationId => metadata */
    private array $paymentIntents = [];

    /** @var array<string, array<string, mixed>> operationId => metadata */
    private array $refundIntents = [];

    public function __construct(
        private readonly ScopedDatabasePort $db,
        private readonly CrmOperationIntentRepository $intents,
    ) {}

    public function scope(): ScopeContext
    {
        return $this->db->scope();
    }

    /**
     * Enqueues a `commerce.payment.initiate` intent BEFORE calling Payments::initiate (S05).
     *
     * @param array<string, mixed> $canonicalInput
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function enqueuePaymentInitiate(
        string $orderId,
        string $idempotencyKey,
        array $canonicalInput,
        array $snapshot,
    ): array {
        $handler = new OrderPaymentWorker(OrderPaymentWorker::KIND_INITIATE);
        $enqueued = $this->intents->enqueue($handler, $orderId, $idempotencyKey, $canonicalInput, $snapshot);
        $opId = (string) $enqueued['operation_id'];

        $this->paymentIntents[$opId] = [
            'operation_id' => $opId,
            'tenant' => $this->tenantKey(),
            'state' => (string) ($enqueued['state'] ?? 'pending'),
            'result_ref' => $enqueued['result_ref'] ?? null,
            'payload' => $snapshot,
        ];

        return $enqueued;
    }

    /**
     * Enqueues a `commerce.payment.refund` intent BEFORE calling Refunds::issue (S05).
     *
     * @param array<string, mixed> $canonicalInput
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function enqueueRefundIssue(
        string $orderId,
        string $idempotencyKey,
        array $canonicalInput,
        array $snapshot,
    ): array {
        $handler = new OrderPaymentWorker(OrderPaymentWorker::KIND_REFUND);
        $enqueued = $this->intents->enqueue($handler, $orderId, $idempotencyKey, $canonicalInput, $snapshot);
        $opId = (string) $enqueued['operation_id'];

        $this->refundIntents[$opId] = [
            'operation_id' => $opId,
            'tenant' => $this->tenantKey(),
            'state' => (string) ($enqueued['state'] ?? 'pending'),
            'result_ref' => $enqueued['result_ref'] ?? null,
            'payload' => $snapshot,
        ];

        return $enqueued;
    }

    /**
     * Finds a payment initiation intent and refreshes its live state via `crm.read_operation_intent_v1`.
     *
     * @return array<string, mixed>|null
     */
    public function findPaymentIntentScoped(
        string $orderId,
        ?string $attemptId = null,
        ?string $paymentReference = null,
        ?string $externalPaymentId = null,
    ): ?array {
        $orderId = strtolower($orderId);
        foreach ($this->paymentIntents as $opId => $entry) {
            if ($entry['tenant'] !== $this->tenantKey()) {
                continue;
            }
            $payload = $entry['payload'];
            if (strtolower((string) ($payload['orderId'] ?? '')) !== $orderId) {
                continue;
            }
            if ($this->matches($payload, $attemptId, $paymentReference, $externalPaymentId, 'attemptId', 'paymentReference', 'externalPaymentId')) {
                $live = $this->intents->read(new OrderPaymentWorker(OrderPaymentWorker::KIND_INITIATE), $opId);
                if ($live === null) {
                    return null;
                }
                $entry['state'] = (string) ($live['state'] ?? $entry['state']);
                $entry['result_ref'] = $live['result_ref'] ?? $entry['result_ref'];
                unset($entry['tenant']);

                return $entry;
            }
        }

        return null;
    }

    /**
     * Finds a refund intent and refreshes its live state via `crm.read_operation_intent_v1`.
     *
     * @return array<string, mixed>|null
     */
    public function findRefundIntentScoped(
        string $orderId,
        ?string $refundId = null,
        ?string $refundReference = null,
        ?string $externalRefundId = null,
    ): ?array {
        $orderId = strtolower($orderId);
        foreach ($this->refundIntents as $opId => $entry) {
            if ($entry['tenant'] !== $this->tenantKey()) {
                continue;
            }
            $payload = $entry['payload'];
            if (strtolower((string) ($payload['orderId'] ?? '')) !== $orderId) {
                continue;
            }
            if ($this->matches($payload, $refundId, $refundReference, $externalRefundId, 'refundId', 'refundReference', 'externalRefundId')) {
                $live = $this->intents->read(new OrderPaymentWorker(OrderPaymentWorker::KIND_REFUND), $opId);
                if ($live === null) {
                    return null;
                }
                $entry['state'] = (string) ($live['state'] ?? $entry['state']);
                $entry['result_ref'] = $live['result_ref'] ?? $entry['result_ref'];
                unset($entry['tenant']);

                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function matches(
        array $payload,
        ?string $id,
        ?string $reference,
        ?string $externalId,
        string $idField,
        string $refField,
        string $extField,
    ): bool {
        if ($id === null && $reference === null && $externalId === null) {
            return false;
        }

        return ($id === null || ($id !== '' && strtolower((string) ($payload[$idField] ?? '')) === strtolower($id)))
            && ($reference === null || ($reference !== '' && ($payload[$refField] ?? null) === $reference))
            && ($externalId === null || ($externalId !== '' && ($payload[$extField] ?? null) === $externalId));
    }

    private function tenantKey(): string
    {
        $scope = $this->scope();

        return implode(':', [$scope->accountId, $scope->incarnation, $scope->binding?->recoveryGeneration, $scope->scopeId]);
    }
}
