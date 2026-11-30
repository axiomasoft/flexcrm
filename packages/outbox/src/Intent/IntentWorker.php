<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Intent;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireOutcome;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;

/**
 * Crash-safe 3-phase remote custody intent dispatcher (`DEFAULT_LIMIT = 1`):
 * - TX1: claims `pending -> submitting` with lease_token + fencing_token, then commits.
 * - Phase 2: invokes RemoteCustodyTransportInterface strictly outside any DB transaction.
 * - TX2: compare-and-swaps `submitting -> completed|published|uncertain|superseded|expired_stale|dead_letter`.
 * - Expired/crashed `submitting` rows transition STRICTLY to `uncertain` (NEVER back to `pending`).
 */
final readonly class IntentWorker
{
    public const int DEFAULT_LIMIT = 1;

    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private JcsCanonicalizer $jcs;

    public function __construct(
        private RemoteCustodyTransportInterface $transport,
        private string $schema = 'integration',
        private IntentState $successTerminalState = IntentState::Completed,
        private bool $rejectFloats = false,
        ?JcsCanonicalizer $jcs = null,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid intent schema "%s".', $this->schema));
        }
        if (! in_array($this->successTerminalState, [IntentState::Completed, IntentState::Published], true)) {
            throw new InvalidArgumentException('IntentWorker successTerminalState must be Completed or Published.');
        }

        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * Persists a durable `pending` intent inside or outside an active transaction.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(
        ConnectionInterface $db,
        string $accountId,
        ?string $scopeId,
        string $intentKind,
        string $idempotencyKey,
        array $payload,
        ?DateTimeImmutable $expiresAt = null,
    ): IntentRecord {
        $raw = json_encode(
            $payload === [] ? (object) [] : $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $this->jcs->canonicalize($raw, $this->rejectFloats);
        $digest = JcsDigest::ofCanonical($canonical)->value;
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();
        $expiresAtSql = $expiresAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        $qSchema = '"'.$this->schema.'"';

        $work = function (ConnectionInterface $tx) use (
            $qSchema,
            $id,
            $accountId,
            $scopeId,
            $intentKind,
            $idempotencyKey,
            $operationId,
            $digest,
            $canonical,
            $expiresAtSql,
        ): IntentRecord {
            try {
                $row = $tx->selectOne(
                    "SELECT * FROM {$qSchema}.enqueue_intent_v1(
                        CAST(? AS uuid),
                        CAST(? AS uuid),
                        CAST(? AS uuid),
                        CAST(? AS text),
                        CAST(? AS varchar(128)),
                        CAST(? AS uuid),
                        CAST(? AS varchar(96)),
                        CAST(? AS jsonb),
                        CAST(? AS timestamptz(6))
                    )",
                    [$id, $accountId, $scopeId, $intentKind, $idempotencyKey, $operationId, $digest, $canonical, $expiresAtSql],
                    false,
                );
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'input_digest mismatch')) {
                    throw new CustodyDigestMismatchException($e->getMessage(), 0, $e);
                }
                throw $e;
            }

            return $this->hydrateIntent($row);
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): IntentRecord => $work($tx))
            : $work($db);
    }

    /**
     * Sweeps expired `submitting` intents strictly to `uncertain` (NEVER `pending`).
     */
    public function expireStaleSubmitting(ConnectionInterface $db, int $limit = 100): int
    {
        IntentState::Submitting->assertTransitionAllowed(IntentState::Uncertain);
        $qSchema = '"'.$this->schema.'"';

        $work = static function (ConnectionInterface $tx) use ($qSchema, $limit): int {
            $row = $tx->selectOne(
                "SELECT {$qSchema}.expire_submitting_intents_v1(CAST(? AS integer)) AS moved",
                [$limit],
                false,
            );
            $val = is_array($row) ? ($row['moved'] ?? 0) : ($row instanceof stdClass ? ($row->moved ?? 0) : 0);

            return (int) $val;
        };

        return $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): int => $work($tx))
            : $work($db);
    }

    /**
     * Claims up to `$limit` (`DEFAULT_LIMIT = 1`) pending intents, executes Phase 2 outside TX,
     * and reconciles state in TX2.
     *
     * @param  (Closure(IntentRecord): bool)|null  $preDispatchFence
     */
    public function processPending(
        ConnectionInterface $db,
        int $limit = self::DEFAULT_LIMIT,
        int $leaseTtlSeconds = 30,
        ?Closure $preDispatchFence = null,
    ): IntentBatchResult {
        return $this->runPass($db, IntentState::Pending, $limit, $leaseTtlSeconds, $preDispatchFence);
    }

    /**
     * Explicitly reconciles `uncertain` intents with the remote endpoint using the original
     * `operation_id` and `idempotency_key`. Never resets intents to `pending`.
     *
     * @param  (Closure(IntentRecord): bool)|null  $preDispatchFence
     */
    public function reconcileUncertain(
        ConnectionInterface $db,
        int $limit = self::DEFAULT_LIMIT,
        int $leaseTtlSeconds = 30,
        ?Closure $preDispatchFence = null,
    ): IntentBatchResult {
        return $this->runPass($db, IntentState::Uncertain, $limit, $leaseTtlSeconds, $preDispatchFence);
    }

    /**
     * @param  (Closure(IntentRecord): bool)|null  $preDispatchFence
     */
    private function runPass(
        ConnectionInterface $db,
        IntentState $claimFromState,
        int $limit,
        int $leaseTtlSeconds,
        ?Closure $preDispatchFence,
    ): IntentBatchResult {
        if ($db->transactionLevel() !== 0) {
            throw new OutboxIoInTransactionException('IntentWorker pass must start outside any open database transaction.');
        }

        if ($limit < 1 || $leaseTtlSeconds < 1) {
            throw new InvalidArgumentException('IntentWorker limit and leaseTtlSeconds must be >= 1.');
        }

        $expiredToUncertain = $this->expireStaleSubmitting($db);
        $claimed = $this->claimIntents($db, $claimFromState, $limit, $leaseTtlSeconds);

        $completed = 0;
        $uncertain = 0;
        $superseded = 0;
        $expiredStale = 0;
        $failed = 0;

        foreach ($claimed as $intent) {
            if ($intent->expiresAtRaw !== null && new DateTimeImmutable($intent->expiresAtRaw) <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                $this->transition($db, $intent, IntentState::ExpiredStale, null, null, 'intent_expired', 'Intent TTL elapsed before dispatch.');
                $expiredStale++;

                continue;
            }

            if ($preDispatchFence !== null && ! $preDispatchFence($intent)) {
                $this->transition($db, $intent, IntentState::Superseded, null, null, 'pre_dispatch_fenced', 'Superseded by pre-dispatch fence.');
                $superseded++;

                continue;
            }

            if ($db->transactionLevel() !== 0) {
                throw new OutboxIoInTransactionException('IntentWorker refuses external dispatch inside an open database transaction.');
            }

            $request = new RemoteCustodyRequest(
                accountId: $intent->accountId,
                scopeId: $intent->scopeId,
                intentKind: $intent->intentKind,
                idempotencyKey: $intent->idempotencyKey,
                operationId: $intent->operationId,
                inputDigest: $intent->inputDigest,
                canonicalPayloadJson: $intent->canonicalPayloadJson,
            );

            $targetState = IntentState::Uncertain;
            $remoteReplayed = null;
            $receiptJson = null;
            $errorCode = null;
            $errorDetail = null;

            try {
                $receipt = $this->transport->dispatch($request);
                $remoteReplayed = $receipt->replayed;
                $receiptJson = json_encode([
                    'operation_id' => $receipt->operationId,
                    'status' => $receipt->result->status,
                    'outcome' => $receipt->result->outcome->value,
                    'replayed' => $receipt->replayed,
                    'revision' => $receipt->result->revision,
                ], JSON_THROW_ON_ERROR);

                if ($receipt->result->outcome === WireOutcome::Applied) {
                    $targetState = $this->successTerminalState;
                } elseif ($receipt->result->outcome === WireOutcome::Unknown
                    || in_array($receipt->result->status, [408, 409, 429], true)
                    || $receipt->result->status >= 500
                ) {
                    $targetState = IntentState::Uncertain;
                    $errorCode = is_string($receipt->result->problem->error_code ?? null)
                        ? $receipt->result->problem->error_code
                        : 'remote_outcome_uncertain';
                } else {
                    $targetState = IntentState::DeadLetter;
                    $errorCode = is_string($receipt->result->problem->error_code ?? null)
                        ? $receipt->result->problem->error_code
                        : 'remote_rejected';
                }
            } catch (Throwable $e) {
                $targetState = IntentState::Uncertain;
                $errorCode = 'transport_exception';
                $errorDetail = $e->getMessage();
            }

            $this->transition($db, $intent, $targetState, $remoteReplayed, $receiptJson, $errorCode, $errorDetail);

            match ($targetState) {
                IntentState::Completed, IntentState::Published => $completed++,
                IntentState::Uncertain => $uncertain++,
                IntentState::Superseded => $superseded++,
                IntentState::ExpiredStale => $expiredStale++,
                default => $failed++,
            };
        }

        return new IntentBatchResult(
            expiredToUncertainCount: $expiredToUncertain,
            claimedCount: count($claimed),
            completedCount: $completed,
            uncertainCount: $uncertain,
            supersededCount: $superseded,
            expiredStaleCount: $expiredStale,
            failedCount: $failed,
        );
    }

    /**
     * @return list<IntentRecord>
     */
    private function claimIntents(
        ConnectionInterface $db,
        IntentState $claimFromState,
        int $limit,
        int $leaseTtlSeconds,
    ): array {
        if ($claimFromState === IntentState::Pending) {
            IntentState::Pending->assertTransitionAllowed(IntentState::Submitting);
        }

        $qSchema = '"'.$this->schema.'"';
        return $db->transaction(function (ConnectionInterface $tx) use ($qSchema, $claimFromState, $limit, $leaseTtlSeconds): array {
            $rows = $tx->select(
                "SELECT * FROM {$qSchema}.claim_intents_v1(
                    CAST(? AS text),
                    CAST(? AS integer),
                    CAST(? AS integer)
                )",
                [$claimFromState->value, $limit, $leaseTtlSeconds],
                false,
            );
            return array_map($this->hydrateIntent(...), $rows);
        });
    }

    private function transition(
        ConnectionInterface $db,
        IntentRecord $intent,
        IntentState $target,
        ?bool $remoteReplayed,
        ?string $receiptJson,
        ?string $errorCode,
        ?string $errorDetail,
    ): void {
        $intent->state->assertTransitionAllowed($target);

        $qSchema = '"'.$this->schema.'"';
        $ok = $db->transaction(static function (ConnectionInterface $tx) use (
            $qSchema,
            $intent,
            $target,
            $remoteReplayed,
            $receiptJson,
            $errorCode,
            $errorDetail,
        ): bool {
            $row = $tx->selectOne(
                "SELECT {$qSchema}.transition_intent_v1(
                    CAST(? AS uuid),
                    CAST(? AS text),
                    CAST(? AS uuid),
                    CAST(? AS bigint),
                    CAST(? AS text),
                    CAST(? AS boolean),
                    CAST(? AS jsonb),
                    CAST(? AS text),
                    CAST(? AS text)
                ) AS ok",
                [
                    $intent->id,
                    $intent->state->value,
                    $intent->leaseToken,
                    $intent->fencingToken,
                    $target->value,
                    $remoteReplayed === null ? null : ($remoteReplayed ? 'true' : 'false'),
                    $receiptJson,
                    $errorCode,
                    $errorDetail,
                ],
                false,
            );

            $val = is_array($row) ? ($row['ok'] ?? false) : ($row instanceof stdClass ? ($row->ok ?? false) : false);

            return $val === true || $val === 1 || $val === '1' || $val === 't';
        });

        if (! $ok) {
            throw new CustodyCasConflictException(sprintf(
                'Intent transition fence lost for intent "%s" (%s -> %s).',
                $intent->id,
                $intent->state->value,
                $target->value,
            ));
        }
    }

    private function hydrateIntent(mixed $row): IntentRecord
    {
        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
        if (! isset($data['id'], $data['state'], $data['operation_id'])) {
            throw new LogicException('Intent store returned an invalid intent record.');
        }

        $replayedRaw = $data['remote_replayed'] ?? null;
        $replayed = match ($replayedRaw) {
            true, 1, '1', 't' => true,
            false, 0, '0', 'f' => false,
            default => null,
        };

        $digest = (string) $data['input_digest'];
        $canonical = $this->jcs->canonicalize((string) $data['payload_jcs'], $this->rejectFloats);
        if (! hash_equals($digest, JcsDigest::ofCanonical($canonical)->value)) {
            throw new CustodyDigestMismatchException(sprintf('Stored payload digest mismatch for intent "%s".', $data['id']));
        }

        return new IntentRecord(
            id: (string) $data['id'],
            accountId: (string) $data['account_id'],
            scopeId: isset($data['scope_id']) && is_string($data['scope_id']) ? $data['scope_id'] : null,
            intentKind: (string) $data['intent_kind'],
            idempotencyKey: (string) $data['idempotency_key'],
            operationId: (string) $data['operation_id'],
            inputDigest: $digest,
            canonicalPayloadJson: $canonical,
            state: IntentState::from((string) $data['state']),
            attempts: (int) ($data['attempts'] ?? 0),
            fencingToken: (int) ($data['fencing_token'] ?? 0),
            leaseToken: isset($data['lease_token']) && is_string($data['lease_token']) ? $data['lease_token'] : null,
            leaseExpiresAtRaw: isset($data['lease_expires_at']) && is_string($data['lease_expires_at']) ? $data['lease_expires_at'] : null,
            expiresAtRaw: isset($data['expires_at']) && is_string($data['expires_at']) ? $data['expires_at'] : null,
            remoteReplayed: $replayed,
        );
    }
}
