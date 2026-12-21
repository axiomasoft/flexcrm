<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Queue;

use App\Operations\CrmOperationIntentHandler;
use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Fenced worker for `commerce.payment.initiate` and `commerce.payment.refund`
 * durable intents (S04/S05/S06).
 *
 * - Reconciles `uncertain` intents by original operationId without issuing duplicate payouts.
 * - Settles via `crm.settle_operation_intent_v1` with fencing token CAS.
 */
final readonly class OrderPaymentWorker implements CrmOperationIntentHandler
{
    public const string KIND_INITIATE = 'commerce.payment.initiate';
    public const string KIND_REFUND = 'commerce.payment.refund';

    public function __construct(
        private string $kind = self::KIND_REFUND,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    public function kind(): string
    {
        return $this->kind;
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

    /**
     * Processes a claimed `commerce.payment.initiate` or `commerce.payment.refund` intent.
     *
     * @param array{
     *   operationId: string,
     *   operationKind: string,
     *   subjectId: string,
     *   state: string,
     *   leaseToken: string,
     *   fencingToken: int,
     *   idemKey: string,
     *   payload: array<string, mixed>,
     *   reconcileOnly?: bool
     * } $claimed
     * @param Closure(array<string, mixed> $payload, string $operationId): array{resultRef: string, receiptDigest?: string} $execute
     * @param (Closure(array<string, mixed> $payload, string $operationId): ?array{resultRef: string, receiptDigest?: string})|null $reconcile
     * @return array{settled: bool, outcome: string, resultRef: ?string, errorCode: ?string, reconciled: bool}
     */
    public function processClaimed(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        array $claimed,
        Closure $execute,
        ?Closure $reconcile = null,
    ): array {
        $operationId = $claimed['operationId'];
        $operationKind = $claimed['operationKind'];
        $payload = $claimed['payload'];
        $isUncertain = ($claimed['state'] ?? '') === 'uncertain' || (bool) ($claimed['reconcileOnly'] ?? false);

        // When outcome was uncertain, ALWAYS reconcile by original operationId first (never duplicate payout).
        if ($isUncertain && $reconcile !== null) {
            $existing = $reconcile($payload, $operationId);
            if ($existing !== null) {
                $digest = $existing['receiptDigest'] ?? $this->digest(['operationId' => $operationId, 'resultRef' => $existing['resultRef'], 'reconciled' => true]);
                $settled = $this->settle($db, $accountId, $companyId, $operationKind, $claimed, 'succeeded', $existing['resultRef'], $digest, null);

                return [
                    'settled' => $settled,
                    'outcome' => 'succeeded',
                    'resultRef' => $existing['resultRef'],
                    'errorCode' => null,
                    'reconciled' => true,
                ];
            }
        }

        try {
            $result = $execute($payload, $operationId);
            $digest = $result['receiptDigest'] ?? $this->digest(['operationId' => $operationId, 'resultRef' => $result['resultRef']]);
            $settled = $this->settle($db, $accountId, $companyId, $operationKind, $claimed, 'succeeded', $result['resultRef'], $digest, null);

            return [
                'settled' => $settled,
                'outcome' => 'succeeded',
                'resultRef' => $result['resultRef'],
                'errorCode' => null,
                'reconciled' => false,
            ];
        } catch (Throwable) {
            $settled = $this->settle($db, $accountId, $companyId, $operationKind, $claimed, 'uncertain', null, null, 'provider_uncertain', 30);

            return [
                'settled' => $settled,
                'outcome' => 'uncertain',
                'resultRef' => null,
                'errorCode' => 'provider_uncertain',
                'reconciled' => false,
            ];
        }
    }

    /**
     * @param array{operationId: string, state: string, leaseToken: string, fencingToken: int} $claimed
     */
    private function settle(
        ConnectionInterface $db,
        string $accountId,
        string $companyId,
        string $operationKind,
        array $claimed,
        string $outcome,
        ?string $resultRef,
        ?string $receiptDigest,
        ?string $errorCode,
        ?int $retryDelaySeconds = null,
    ): bool {
        $binding = $db->selectOne('SELECT incarnation, recovery_generation FROM public.tenant_binding LIMIT 1');
        $incarnation = (string) $binding->incarnation;
        $generation = (string) $binding->recovery_generation;
        $expectedState = $claimed['state'] === 'pending' ? 'submitting' : $claimed['state'];

        $ok = $db->scalar(
            'SELECT crm.settle_operation_intent_v1(?::uuid, ?::uuid, ?, ?::uuid, ?, ?::uuid, ?::bigint, ?, ?::uuid, ?, ?, ?::integer, ?::text, ?::text)',
            [
                $accountId,
                $companyId,
                $operationKind,
                $claimed['operationId'],
                $expectedState,
                $claimed['leaseToken'],
                $claimed['fencingToken'],
                $outcome,
                $resultRef,
                $receiptDigest,
                $errorCode,
                $retryDelaySeconds,
                $incarnation,
                $generation,
            ],
        );

        return (bool) $ok;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function digest(array $data): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalizeValue((object) $data, zeroFloat: true))->value;
    }
}
