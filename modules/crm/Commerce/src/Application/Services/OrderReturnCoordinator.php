<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Services;

use App\Operations\CrmOperationIntentHandler;
use App\Operations\CrmOperationIntentRepository;
use Closure;
use Commerz\Identity\IdempotencyKey;
use Commerz\Sales\Common\Data\LineQuantity;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderLineId;
use Commerz\Sales\Returns\Contracts\Returns;
use Commerz\Sales\Returns\Data\ReceiveReturn;
use Commerz\Sales\Returns\Data\RequestReturn;
use Commerz\Sales\Returns\Data\ReturnId;
use Commerz\Sales\Returns\Enums\ReturnDisposition;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReconcileStockOrderRepository;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Sole owner of Returns::request and Returns::receive in FlexCRM.
 * Enforces deterministic return:v1:<sha256> keys, narrow crm.read_commerce_order_return_v1
 * cross-operator projection, CAS digest checks, and single-movement inspection/restock semantics.
 */
final readonly class OrderReturnCoordinator implements CrmOperationIntentHandler
{
    /**
     * @param null|Closure(ScopeContext, string, string): void $authorizer (scope, orderId, action) -> void or throws
     */
    public function __construct(
        private CrmOperationIntentRepository $intents,
        private ReconcileStockOrderRepository $repository,
        private JcsCanonicalizer $jcs,
        private ?Closure $authorizer = null,
    ) {}

    public function kind(): string
    {
        return 'commerce.order.inventory';
    }

    public function maxReconciliationAttempts(): int
    {
        return 8;
    }

    public function authorize(ScopeContext $scope, string $actorId, string $subjectId, string $action): void
    {
        if ($scope->scopeId === null || $scope->actorId !== $actorId || $subjectId === '') {
            throw CommerceProblems::denied();
        }
        if ($this->authorizer !== null) {
            ($this->authorizer)($scope, $subjectId, $action);
        }
    }

    public function submit(array $command, int $deadlineNs): array
    {
        return ['state' => 'uncertain', 'error_code' => 'operation.unconfirmed'];
    }

    public function reconcile(array $command, int $deadlineNs): ?array
    {
        return null;
    }

    public function project(array $command, array $outcome): void {}

    public static function requestIdempotencyKey(string $accountId, string $companyId, string $orderId, string $returnRequestRef): string
    {
        $raw = sprintf(
            'request:%s:%s:%s:%s',
            strtolower($accountId),
            strtolower($companyId),
            strtolower($orderId),
            strtolower($returnRequestRef),
        );

        return 'return:v1:'.hash('sha256', $raw);
    }

    public static function receiveIdempotencyKey(string $accountId, string $companyId, string $orderId, string $returnId): string
    {
        $raw = sprintf(
            'receive:%s:%s:%s:%s',
            strtolower($accountId),
            strtolower($companyId),
            strtolower($orderId),
            strtolower($returnId),
        );

        return 'return:v1:'.hash('sha256', $raw);
    }

    /**
     * Requests an order return via Commerz Returns::request.
     *
     * @param list<array{orderLineId: string, quantity: int, reason: string}> $lines
     * @return array{operationId: string, state: string, returnId: ?string, idempotencyKey: string, replayed: bool}
     */
    public function request(
        string $orderId,
        string $returnRequestRef,
        array $lines,
        ?string $clientKey = null,
    ): array {
        $this->assertNoFloats($lines);
        $scope = $this->repository->scope();
        $this->authorize($scope, (string) $scope->actorId, $orderId, 'return.request');

        $normalizedLines = $this->normalizeRequestLines($lines);
        $canonicalInput = [
            'stage' => 'request',
            'orderId' => strtolower($orderId),
            'returnRequestRef' => strtolower($returnRequestRef),
            'lines' => $normalizedLines,
        ];
        $digest = $this->digest($canonicalInput);
        $key = self::requestIdempotencyKey($scope->accountId, (string) $scope->scopeId, $orderId, $returnRequestRef);

        // Check narrow authorized projection first so a second authorized operator reuses the same operationId.
        $existing = $this->repository->readOrderReturnProjection(
            orderId: $orderId,
            returnRequestRef: $returnRequestRef,
            stage: 'request',
            returnId: null,
            digest: $digest,
        );
        if ($existing !== null) {
            return [
                'operationId' => (string) $existing['operation_id'],
                'state' => (string) $existing['state'],
                'returnId' => $existing['return_id'] !== null ? (string) $existing['return_id'] : null,
                'idempotencyKey' => $key,
                'replayed' => true,
            ];
        }

        $snapshot = [
            'returnStage' => 'request',
            'returnRequestRef' => strtolower($returnRequestRef),
            'lines' => $normalizedLines,
            'clientKey' => $clientKey,
        ];

        try {
            $enqueued = $this->intents->enqueue($this, $orderId, $key, $canonicalInput, $snapshot);
        } catch (DomainProblem|QueryException $error) {
            // After 55P03 or competing P0001, re-read the narrow projection & digest to avoid duplicate effect.
            $rechecked = $this->repository->readOrderReturnProjection(
                orderId: $orderId,
                returnRequestRef: $returnRequestRef,
                stage: 'request',
                returnId: null,
                digest: $digest,
            );
            if ($rechecked !== null) {
                return [
                    'operationId' => (string) $rechecked['operation_id'],
                    'state' => (string) $rechecked['state'],
                    'returnId' => $rechecked['return_id'] !== null ? (string) $rechecked['return_id'] : null,
                    'idempotencyKey' => $key,
                    'replayed' => true,
                ];
            }
            throw $error;
        }

        if (($enqueued['state'] ?? '') === 'succeeded' && ($enqueued['result_ref'] ?? null) !== null) {
            return [
                'operationId' => (string) $enqueued['operation_id'],
                'state' => 'succeeded',
                'returnId' => (string) $enqueued['result_ref'],
                'idempotencyKey' => $key,
                'replayed' => true,
            ];
        }

        /** @var Returns $returns */
        $returns = $this->resolve(Returns::class);
        $lineQuantities = [];
        $reasons = [];
        foreach ($normalizedLines as $l) {
            $lineQuantities[] = new LineQuantity(
                lineId: OrderLineId::fromString($l['orderLineId']),
                quantity: $l['quantity'],
            );
            if ($l['reason'] !== '') {
                $reasons[] = $l['reason'];
            }
        }

        $created = $returns->request(new RequestReturn(
            order: OrderId::fromString($orderId),
            lines: $lineQuantities,
            reason: $reasons !== [] ? implode('; ', $reasons) : null,
            idempotencyKey: IdempotencyKey::of($key),
        ));

        return [
            'operationId' => (string) $enqueued['operation_id'],
            'state' => 'succeeded',
            'returnId' => $created->id->value,
            'idempotencyKey' => $key,
            'replayed' => false,
        ];
    }

    /**
     * Receives a previously requested return via Commerz Returns::receive.
     * Received without restock stays in inspection; restock=true releases into available pool.
     *
     * @param list<array{orderLineId: string, quantity: int, restock: bool, locationId?: ?string, reason?: string}> $lines
     * @return array{operationId: string, state: string, returnId: ?string, idempotencyKey: string, replayed: bool, placement: string}
     */
    public function receive(
        string $orderId,
        string $returnRequestRef,
        string $returnId,
        array $lines,
        ?string $clientKey = null,
    ): array {
        $this->assertNoFloats($lines);
        if ($returnId === '') {
            throw CommerceProblems::invalid();
        }
        $scope = $this->repository->scope();
        $this->authorize($scope, (string) $scope->actorId, $orderId, 'return.receive');

        $normalizedLines = $this->normalizeReceiveLines($lines);
        $hasRestock = false;
        $locationCode = null;
        $restockLines = [];
        foreach ($normalizedLines as $l) {
            if ($l['restock']) {
                $hasRestock = true;
                $restockLines[] = new LineQuantity(
                    lineId: OrderLineId::fromString($l['orderLineId']),
                    quantity: $l['quantity'],
                );
            }
            if ($l['locationId'] !== null && $locationCode === null) {
                $locationCode = $l['locationId'];
            }
        }
        $placement = $hasRestock ? 'restock' : 'inspection';

        $canonicalInput = [
            'stage' => 'receive',
            'orderId' => strtolower($orderId),
            'returnRequestRef' => strtolower($returnRequestRef),
            'returnId' => strtolower($returnId),
            'lines' => $normalizedLines,
        ];
        $digest = $this->digest($canonicalInput);
        $key = self::receiveIdempotencyKey($scope->accountId, (string) $scope->scopeId, $orderId, $returnId);

        // Verify link to original returnRequestRef and check existing receive projection.
        $existing = $this->repository->readOrderReturnProjection(
            orderId: $orderId,
            returnRequestRef: $returnRequestRef,
            stage: 'receive',
            returnId: $returnId,
            digest: $digest,
        );
        if ($existing !== null) {
            return [
                'operationId' => (string) $existing['operation_id'],
                'state' => (string) $existing['state'],
                'returnId' => $existing['return_id'] !== null ? (string) $existing['return_id'] : $returnId,
                'idempotencyKey' => $key,
                'replayed' => true,
                'placement' => $placement,
            ];
        }

        $snapshot = [
            'returnStage' => 'receive',
            'returnRequestRef' => strtolower($returnRequestRef),
            'returnId' => strtolower($returnId),
            'lines' => $normalizedLines,
            'placement' => $placement,
            'clientKey' => $clientKey,
        ];

        try {
            $enqueued = $this->intents->enqueue($this, $orderId, $key, $canonicalInput, $snapshot);
        } catch (DomainProblem|QueryException $error) {
            $rechecked = $this->repository->readOrderReturnProjection(
                orderId: $orderId,
                returnRequestRef: $returnRequestRef,
                stage: 'receive',
                returnId: $returnId,
                digest: $digest,
            );
            if ($rechecked !== null) {
                return [
                    'operationId' => (string) $rechecked['operation_id'],
                    'state' => (string) $rechecked['state'],
                    'returnId' => $rechecked['return_id'] !== null ? (string) $rechecked['return_id'] : $returnId,
                    'idempotencyKey' => $key,
                    'replayed' => true,
                    'placement' => $placement,
                ];
            }
            throw $error;
        }

        if (($enqueued['state'] ?? '') === 'succeeded' && ($enqueued['result_ref'] ?? null) !== null) {
            return [
                'operationId' => (string) $enqueued['operation_id'],
                'state' => 'succeeded',
                'returnId' => (string) $enqueued['result_ref'],
                'idempotencyKey' => $key,
                'replayed' => true,
                'placement' => $placement,
            ];
        }

        /** @var Returns $returns */
        $returns = $this->resolve(Returns::class);
        $received = $returns->receive(new ReceiveReturn(
            return: ReturnId::fromString($returnId),
            restock: $restockLines,
            locationCode: $locationCode,
            disposition: $hasRestock ? ReturnDisposition::Restock : null,
        ));

        return [
            'operationId' => (string) $enqueued['operation_id'],
            'state' => 'succeeded',
            'returnId' => $received->id->value,
            'idempotencyKey' => $key,
            'replayed' => false,
            'placement' => $placement,
        ];
    }

    /**
     * Reads the narrow return projection after verifying authorization.
     */
    public function readProjection(
        string $orderId,
        string $returnRequestRef,
        string $stage,
        ?string $returnId = null,
        ?string $digest = null,
        ?string $operationId = null,
    ): ?array {
        $scope = $this->repository->scope();
        $this->authorize($scope, (string) $scope->actorId, $orderId, 'return.read');

        return $this->repository->readOrderReturnProjection(
            orderId: $orderId,
            returnRequestRef: $returnRequestRef,
            stage: $stage,
            returnId: $returnId,
            digest: $digest,
            operationId: $operationId,
        );
    }

    private function digest(array $input): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue((object) $input, zeroFloat: true))->value;
    }

    private function assertNoFloats(array $data): void
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($data);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }
    }

    /**
     * @return list<array{orderLineId: string, quantity: int, reason: string}>
     */
    private function normalizeRequestLines(array $lines): array
    {
        if ($lines === []) {
            throw CommerceProblems::invalid();
        }
        $normalized = [];
        foreach ($lines as $l) {
            $qty = $l['quantity'] ?? 0;
            if (! is_int($qty) || $qty <= 0 || empty($l['orderLineId'])) {
                throw CommerceProblems::invalid();
            }
            $normalized[] = [
                'orderLineId' => strtolower((string) $l['orderLineId']),
                'quantity' => $qty,
                'reason' => trim((string) ($l['reason'] ?? '')),
            ];
        }
        usort($normalized, static fn (array $a, array $b): int => $a['orderLineId'] <=> $b['orderLineId']);

        return $normalized;
    }

    /**
     * @return list<array{orderLineId: string, quantity: int, restock: bool, locationId: ?string, reason: string}>
     */
    private function normalizeReceiveLines(array $lines): array
    {
        if ($lines === []) {
            throw CommerceProblems::invalid();
        }
        $normalized = [];
        foreach ($lines as $l) {
            $qty = $l['quantity'] ?? 0;
            if (! is_int($qty) || $qty <= 0 || empty($l['orderLineId'])) {
                throw CommerceProblems::invalid();
            }
            $normalized[] = [
                'orderLineId' => strtolower((string) $l['orderLineId']),
                'quantity' => $qty,
                'restock' => (bool) ($l['restock'] ?? false),
                'locationId' => isset($l['locationId']) && $l['locationId'] !== '' ? strtolower((string) $l['locationId']) : null,
                'reason' => trim((string) ($l['reason'] ?? '')),
            ];
        }
        usort($normalized, static fn (array $a, array $b): int => $a['orderLineId'] <=> $b['orderLineId']);

        return $normalized;
    }

    private function resolve(string $class): object
    {
        if (! function_exists('app') || ! app()->bound($class)) {
            throw CommerceProblems::fromCode('commerce_unavailable', 503);
        }
        $driver = app($class);
        if (! is_object($driver)) {
            throw CommerceProblems::fromCode('commerce_unavailable', 503);
        }

        return $driver;
    }
}
