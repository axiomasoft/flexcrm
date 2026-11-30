<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Consumer;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use Generator;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Fenced outbox delivery consumer enforcing:
 * - MAX_ATTEMPTS = 12 synchronized with SQL claim/fail functions.
 * - Out-of-order stream gaps deferred via `releasedelivery` (decrementing `attempts` and
 *   incrementing `out_of_order_deferrals` so retry budget is never exhausted).
 * - Equal Jitter [B/2, B] retries and worker_leases fencing token verification.
 * - Zero handler execution inside open database transactions.
 */
final readonly class FencedConsumer
{
    public const int MAX_ATTEMPTS = 12;

    public const int DEFAULT_MAX_DEFERRALS = 120;

    public const int DEFAULT_LEASE_TTL_SECONDS = 30;

    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    /**
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public function __construct(
        private string $schema = 'integration',
        private int $maxDeferrals = self::DEFAULT_MAX_DEFERRALS,
        private bool $enforceOrdering = true,
        private ?int $deferDelayOverrideSeconds = null,
        private ?int $retryDelayOverrideSeconds = null,
        private ?Closure $randomInt = null,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid consumer schema "%s".', $this->schema));
        }

        if ($this->maxDeferrals < 1) {
            throw new InvalidArgumentException('maxDeferrals must be >= 1.');
        }
    }

    public function consumeBatch(
        ConnectionInterface $db,
        ConsumerHandlerInterface $handler,
        string $workerId,
        int $limit = 50,
        ?WorkerLease $workerLease = null,
        int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
        ?int $deadlineNs = null,
    ): ConsumeBatchResult {
        if ($db->transactionLevel() !== 0) {
            throw new OutboxIoInTransactionException('FencedConsumer::consumeBatch() must start outside any open transaction.');
        }

        $consumerName = $handler->consumerName();
        if ($consumerName === '' || $workerId === '' || $limit < 1) {
            throw new InvalidArgumentException('Consumer name, workerId, and positive limit are required.');
        }

        if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
            return new ConsumeBatchResult(0, 0, 0, 0, 0, deadlineReached: true);
        }

        $leaseManager = new WorkerLeaseManager($this->schema);
        $lease = $workerLease ?? $this->acquireDeliveryWorkerLease($db, $leaseManager, $consumerName, $workerId, $leaseTtlSeconds);
        $claims = $this->claimsUntilDeadline($db, $consumerName, $workerId, $limit, $lease, $leaseTtlSeconds, $deadlineNs);
        $claimedCount = 0;
        $acked = 0;
        $deferred = 0;
        $failed = 0;
        $deadLettered = 0;

        /** @var array<string, int> $batchAckedSeq */
        $batchAckedSeq = [];

        foreach ($claims as $entry) {
            $claimedCount++;
            $delivery = $entry['delivery'];
            $envelope = $delivery->envelope;
            $streamKey = $envelope->orderingKey;

            $currentAckedSeq = $batchAckedSeq[$streamKey] ?? $entry['lastAckedSeq'];
            $expectedNext = $currentAckedSeq + 1;
            $minOtherActive = $entry['minOtherActiveSeq'];
            $hasEarlierPending = $minOtherActive !== null
                && $minOtherActive > $currentAckedSeq
                && $minOtherActive < $envelope->orderingSeq;

            if ($this->enforceOrdering && ($hasEarlierPending || $envelope->orderingSeq > $expectedNext)) {
                $res = $this->releaseDelivery($db, $delivery, $workerLease);
                $deferred++;
                if ($res['newState'] === 'dead_letter') {
                    $deadLettered++;
                }

                continue;
            }

            if ($db->transactionLevel() !== 0) {
                throw new OutboxIoInTransactionException('Consumer handler cannot execute inside an open transaction.');
            }

            $error = null;
            try {
                $handler->handle($delivery);
            } catch (Throwable $e) {
                $error = $e;
            }

            $transactionLevel = $db->transactionLevel();
            if ($error instanceof RuntimePoisonedException) {
                throw $error;
            }
            if ($transactionLevel !== 0) {
                throw new RuntimePoisonedException('Consumer handler left an open database transaction.', 0, $error);
            }

            if ($error instanceof OutOfOrderDeliveryException) {
                $res = $this->releaseDelivery($db, $delivery, $workerLease);
                $deferred++;
                if ($res['newState'] === 'dead_letter') {
                    $deadLettered++;
                }

                continue;
            }
            if ($error !== null) {
                $res = $this->failDelivery($db, $delivery, $error, $workerLease);
                $failed++;
                if ($res['newState'] === 'dead_letter') {
                    $deadLettered++;
                }

                continue;
            }

            $ackedOk = $this->ackDelivery($db, $delivery, $workerLease);
            if (! $ackedOk) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while acknowledging delivery "%s" for consumer "%s".',
                    $delivery->deliveryId,
                    $consumerName,
                ));
            }

            $acked++;
            $batchAckedSeq[$streamKey] = max($currentAckedSeq, $envelope->orderingSeq);
        }

        if ($workerLease === null) {
            $leaseManager->release($db, $lease);
        }

        return new ConsumeBatchResult(
            claimedCount: $claimedCount,
            ackedCount: $acked,
            deferredCount: $deferred,
            failedCount: $failed,
            deadLetteredCount: $deadLettered,
            deadlineReached: $deadlineNs !== null && hrtime(true) >= $deadlineNs,
        );
    }

    /**
     * @return Generator<int, array{delivery: ConsumedDelivery, lastAckedSeq: int, minOtherActiveSeq: ?int}>
     */
    private function claimsUntilDeadline(
        ConnectionInterface $db,
        string $consumerName,
        string $workerId,
        int $limit,
        WorkerLease $workerLease,
        int $leaseTtlSeconds,
        ?int $deadlineNs,
    ): Generator {
        if ($deadlineNs === null) {
            yield from $this->claimBatch($db, $consumerName, $workerId, $limit, $workerLease, $leaseTtlSeconds);

            return;
        }

        // Claim one delivery at a time so stopping at the deadline leaves no unstarted leases.
        for ($i = 0; $i < $limit && hrtime(true) < $deadlineNs; $i++) {
            $claimed = $this->claimBatch($db, $consumerName, $workerId, 1, $workerLease, $leaseTtlSeconds);
            if ($claimed === []) {
                return;
            }

            yield $claimed[0];
        }
    }

    private function acquireDeliveryWorkerLease(
        ConnectionInterface $db,
        WorkerLeaseManager $manager,
        string $consumerName,
        string $workerId,
        int $ttlSeconds,
    ): WorkerLease {
        $leaseKey = 'outbox:consumer:'.hash('sha256', $consumerName."\0".$workerId);

        return $manager->acquire($db, $leaseKey, $workerId, $ttlSeconds)
            ?? throw new WorkerLeaseLostException('Unable to acquire the delivery worker lease.');
    }

    /**
     * @return list<array{delivery: ConsumedDelivery, lastAckedSeq: int, minOtherActiveSeq: ?int}>
     */
    public function claimBatch(
        ConnectionInterface $db,
        string $consumerName,
        string $workerId,
        int $limit = 50,
        ?WorkerLease $workerLease = null,
        int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
    ): array {
        $workerLease ??= $this->acquireDeliveryWorkerLease(
            $db,
            new WorkerLeaseManager($this->schema),
            $consumerName,
            $workerId,
            $leaseTtlSeconds,
        );
        $qSchema = '"'.$this->schema.'"';

        /** @var list<mixed> $rows */
        try {
            $rows = $db->transaction(static function (ConnectionInterface $tx) use (
                $qSchema,
                $consumerName,
                $workerId,
                $leaseTtlSeconds,
                $limit,
                $workerLease,
            ): array {
                return $tx->select(
                    "SELECT * FROM {$qSchema}.claim_deliveries_v1(
                        CAST(? AS text),
                        CAST(? AS text),
                        CAST(? AS integer),
                        CAST(? AS integer),
                        CAST(? AS text),
                        CAST(? AS bigint)
                    )",
                    [
                        $consumerName,
                        $workerId,
                        $leaseTtlSeconds,
                        $limit,
                        $workerLease->leaseKey,
                        $workerLease->fencingToken,
                    ],
                    false,
                );
            });
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'worker_lease_fence_lost')) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while claiming deliveries for consumer "%s".',
                    $consumerName,
                ), 0, $e);
            }

            throw $e;
        }

        $result = [];
        foreach ($rows as $row) {
            $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
            $payloadRaw = (string) ($data['payload_jcs'] ?? '{}');
            /** @var array<string, mixed> $payload */
            $payload = json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR);

            $envelope = new EventEnvelope(
                eventId: (string) $data['event_id'],
                eventType: (string) $data['event_type'],
                schemaVersion: (int) $data['schema_version'],
                occurredAt: new DateTimeImmutable((string) $data['occurred_at']),
                producerCell: (string) $data['producer_cell'],
                routingScope: (string) $data['routing_scope'],
                accountId: (string) $data['account_id'],
                scopeId: isset($data['company_id']) && is_string($data['company_id']) ? $data['company_id'] : null,
                originScopeType: (string) $data['origin_scope_type'],
                originScopeId: (string) $data['origin_scope_id'],
                actorType: (string) $data['actor_type'],
                actorId: isset($data['actor_id']) && is_string($data['actor_id']) ? $data['actor_id'] : null,
                activeRoleId: isset($data['active_role_id']) && is_string($data['active_role_id']) ? $data['active_role_id'] : null,
                orderingKey: (string) $data['stream_key'],
                orderingSeq: (int) $data['stream_seq'],
                revision: (int) $data['revision'],
                payloadSha256: (string) $data['payload_digest'],
                traceparent: isset($data['traceparent']) && is_string($data['traceparent']) ? $data['traceparent'] : null,
                causationId: isset($data['causation_id']) && is_string($data['causation_id']) ? $data['causation_id'] : null,
                correlationId: isset($data['correlation_id']) && is_string($data['correlation_id']) ? $data['correlation_id'] : null,
                payload: $payload,
            );

            $delivery = new ConsumedDelivery(
                deliveryId: (string) $data['delivery_id'],
                deliveryCreatedAtRaw: (string) $data['delivery_created_at'],
                eventId: (string) $data['event_id'],
                eventCreatedAtRaw: (string) $data['event_created_at'],
                leaseToken: (string) $data['lease_token'],
                workerFencingToken: $workerLease->fencingToken,
                attempts: (int) $data['attempts'],
                outOfOrderDeferrals: (int) $data['out_of_order_deferrals'],
                envelope: $envelope,
                workerLeaseKey: $workerLease->leaseKey,
            );

            $minOther = isset($data['min_other_active_seq']) && is_numeric($data['min_other_active_seq'])
                ? (int) $data['min_other_active_seq']
                : null;

            $result[] = [
                'delivery' => $delivery,
                'lastAckedSeq' => (int) ($data['last_acked_seq'] ?? 0),
                'minOtherActiveSeq' => $minOther,
            ];
        }

        return $result;
    }

    public function ackDelivery(
        ConnectionInterface $db,
        ConsumedDelivery $delivery,
        ?WorkerLease $workerLease = null,
    ): bool {
        $qSchema = '"'.$this->schema.'"';

        /** @var bool $acked */
        $acked = $db->transaction(static function (ConnectionInterface $tx) use ($qSchema, $delivery, $workerLease): bool {
            $row = $tx->selectOne(
                "SELECT {$qSchema}.ackdelivery(
                    CAST(? AS timestamptz(6)),
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS text),
                    CAST(? AS bigint)
                ) AS acked",
                [
                    $delivery->deliveryCreatedAtRaw,
                    $delivery->deliveryId,
                    $delivery->leaseToken,
                    $workerLease?->leaseKey ?? $delivery->workerLeaseKey,
                    $workerLease?->fencingToken ?? $delivery->workerFencingToken,
                ],
                false,
            );

            $val = match (true) {
                is_array($row) => $row['acked'] ?? null,
                $row instanceof stdClass => $row->acked ?? null,
                default => null,
            };

            return $val === true || $val === 1 || $val === '1' || $val === 't';
        });

        return $acked;
    }

    /**
     * Releases a leased delivery back to `pending` due to out-of-order stream gap.
     * Decrements `attempts` (preserving MAX_ATTEMPTS = 12) and increments `out_of_order_deferrals`.
     *
     * @return array{released: bool, newState: ?string, outOfOrderDeferrals: int, attempts: int}
     */
    public function releaseDelivery(
        ConnectionInterface $db,
        ConsumedDelivery $delivery,
        ?WorkerLease $workerLease = null,
    ): array {
        $nextDeferral = $delivery->outOfOrderDeferrals + 1;
        $deferSeconds = $this->deferDelayOverrideSeconds ?? max(
            1,
            intdiv(EqualJitterBackoff::forOutOfOrderDeferral($nextDeferral, $this->randomInt) + 999, 1000),
        );

        $qSchema = '"'.$this->schema.'"';
        /** @var array{released: bool, newState: ?string, outOfOrderDeferrals: int, attempts: int} $result */
        $result = $db->transaction(function (ConnectionInterface $tx) use (
            $qSchema,
            $delivery,
            $deferSeconds,
            $workerLease,
        ): array {
            $row = $tx->selectOne(
                "SELECT released, new_state, out_of_order_deferrals, attempts
                   FROM {$qSchema}.releasedelivery(
                       CAST(? AS timestamptz(6)),
                       CAST(? AS uuid),
                       CAST(? AS uuid),
                       CAST(? AS integer),
                       CAST(? AS integer),
                       CAST(? AS text),
                       CAST(? AS bigint)
                   )",
                [
                    $delivery->deliveryCreatedAtRaw,
                    $delivery->deliveryId,
                    $delivery->leaseToken,
                    $deferSeconds,
                    $this->maxDeferrals,
                    $workerLease?->leaseKey ?? $delivery->workerLeaseKey,
                    $workerLease?->fencingToken ?? $delivery->workerFencingToken,
                ],
                false,
            );

            $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
            $releasedRaw = $data['released'] ?? false;
            $released = $releasedRaw === true || $releasedRaw === 1 || $releasedRaw === '1' || $releasedRaw === 't';
            if (! $released) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while releasing out-of-order delivery "%s".',
                    $delivery->deliveryId,
                ));
            }

            return [
                'released' => true,
                'newState' => isset($data['new_state']) && is_string($data['new_state']) ? $data['new_state'] : null,
                'outOfOrderDeferrals' => (int) ($data['out_of_order_deferrals'] ?? 0),
                'attempts' => (int) ($data['attempts'] ?? 0),
            ];
        });

        return $result;
    }

    /**
     * Records a retryable delivery failure using Equal Jitter [B/2, B], moving to `dead_letter`
     * when `attempts >= MAX_ATTEMPTS` (12).
     *
     * @return array{recorded: bool, newState: ?string, attempts: int}
     */
    public function failDelivery(
        ConnectionInterface $db,
        ConsumedDelivery $delivery,
        Throwable $error,
        ?WorkerLease $workerLease = null,
    ): array {
        $backoffSeconds = $this->retryDelayOverrideSeconds ?? max(
            1,
            intdiv(EqualJitterBackoff::forDeliveryRetry(max(1, $delivery->attempts), $this->randomInt) + 999, 1000),
        );

        $qSchema = '"'.$this->schema.'"';
        /** @var array{recorded: bool, newState: ?string, attempts: int} $result */
        $result = $db->transaction(static function (ConnectionInterface $tx) use (
            $qSchema,
            $delivery,
            $backoffSeconds,
            $error,
            $workerLease,
        ): array {
            $code = (string) $error->getCode();
            $errorCode = $code !== '' && $code !== '0' ? $code : 'consumer_handler_failed';

            $row = $tx->selectOne(
                "SELECT recorded, new_state, attempts
                   FROM {$qSchema}.faildelivery(
                       CAST(? AS timestamptz(6)),
                       CAST(? AS uuid),
                       CAST(? AS uuid),
                       CAST(? AS integer),
                       CAST(? AS text),
                       CAST(? AS text),
                       CAST(? AS text),
                       CAST(? AS bigint)
                   )",
                [
                    $delivery->deliveryCreatedAtRaw,
                    $delivery->deliveryId,
                    $delivery->leaseToken,
                    $backoffSeconds,
                    $errorCode,
                    $error->getMessage(),
                    $workerLease?->leaseKey ?? $delivery->workerLeaseKey,
                    $workerLease?->fencingToken ?? $delivery->workerFencingToken,
                ],
                false,
            );

            $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
            $recRaw = $data['recorded'] ?? false;
            $recorded = $recRaw === true || $recRaw === 1 || $recRaw === '1' || $recRaw === 't';
            if (! $recorded) {
                throw new WorkerLeaseLostException(sprintf(
                    'Lost lease fence while failing delivery "%s".',
                    $delivery->deliveryId,
                ));
            }

            return [
                'recorded' => true,
                'newState' => isset($data['new_state']) && is_string($data['new_state']) ? $data['new_state'] : null,
                'attempts' => (int) ($data['attempts'] ?? 0),
            ];
        });

        return $result;
    }
}
