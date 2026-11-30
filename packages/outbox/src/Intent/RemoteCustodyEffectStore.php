<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Intent;

use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireOutcome;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;

/**
 * Three-phase durable custody store enforcing S04/S05:
 * - TX1 (`lockForUpdate`): allocates UUIDv7 operation_id + RFC 8785 JCS input_digest BEFORE any external call.
 * - Phase 2: network call executed strictly at transactionLevel() === 0 (never clearing custody on timeout/unknown/409).
 * - TX2: compare-and-swap finalize on `(id, scope_id, expected_status, operation_id)`, succeeding idempotently
 *   even when the remote cell returns `replayed === true`.
 */
final readonly class RemoteCustodyEffectStore
{
    private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    private JcsCanonicalizer $jcs;

    public function __construct(
        private string $schema = 'integration',
        private string $table = 'effects',
        private bool $useDefinerRoutines = true,
        private bool $rejectFloats = false,
        ?JcsCanonicalizer $jcs = null,
    ) {
        if (preg_match(self::IDENTIFIER_PATTERN, $this->schema) !== 1
            || preg_match(self::IDENTIFIER_PATTERN, $this->table) !== 1
        ) {
            throw new InvalidArgumentException('Invalid schema or table identifier for RemoteCustodyEffectStore.');
        }

        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * TX1: Durably reserves or returns an existing local custody effect under `FOR UPDATE` locking.
     *
     * @param  array<string, mixed>  $payload
     * @return array{record: CustodyEffectRecord, canonicalPayloadJson: string}
     */
    public function prepareOperation(
        ConnectionInterface $db,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        array $payload,
        string $initialStatus = 'pending_local',
    ): array {
        $raw = json_encode(
            $payload === [] ? (object) [] : $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
        $canonical = $this->jcs->canonicalize($raw, $this->rejectFloats);
        $digest = JcsDigest::ofCanonical($canonical)->value;

        $work = function (ConnectionInterface $tx) use (
            $accountId,
            $scopeId,
            $effectKind,
            $idempotencyKey,
            $digest,
            $initialStatus,
        ): CustodyEffectRecord {
            return $this->useDefinerRoutines
                ? $this->allocateViaDefiner($tx, $accountId, $scopeId, $effectKind, $idempotencyKey, $digest, $initialStatus)
                : $this->allocateDirect($tx, $accountId, $scopeId, $effectKind, $idempotencyKey, $digest, $initialStatus);
        };

        $record = $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): CustodyEffectRecord => $work($tx))
            : $work($db);

        return [
            'record' => $record,
            'canonicalPayloadJson' => $canonical,
        ];
    }

    /**
     * Phase 2: Executes remote custody transport strictly outside any database transaction.
     */
    public function dispatchRemote(
        ConnectionInterface $db,
        RemoteCustodyTransportInterface $transport,
        RemoteCustodyRequest $request,
    ): WireReceipt {
        if ($db->transactionLevel() !== 0) {
            throw new OutboxIoInTransactionException(
                'Remote custody transport dispatch is forbidden inside an open database transaction.'
            );
        }

        return $transport->dispatch($request);
    }

    /**
     * TX2: Compare-and-swap finalization keyed on `(id, scope_id, expected_status, operation_id)`.
     * Succeeds idempotently when the row has already reached `$targetStatus` (e.g. crash recovery
     * or `replayed === true` from remote).
     *
     * @param  array<string, mixed>|null  $resultData
     */
    public function finalizeCas(
        ConnectionInterface $db,
        string $id,
        ?string $scopeId,
        string $expectedStatus,
        string $operationId,
        string $targetStatus,
        bool $remoteReplayed = false,
        ?int $remoteStatus = null,
        ?array $resultData = null,
        ?string $errorCode = null,
    ): CustodyFinalizeResult {
        $resultJson = $resultData === null
            ? null
            : $this->jcs->canonicalize(
                json_encode($resultData === [] ? (object) [] : $resultData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $this->rejectFloats,
            );

        $work = function (ConnectionInterface $tx) use (
            $id,
            $scopeId,
            $expectedStatus,
            $operationId,
            $targetStatus,
            $remoteReplayed,
            $remoteStatus,
            $resultJson,
            $errorCode,
        ): CustodyFinalizeResult {
            return $this->useDefinerRoutines
                ? $this->finalizeViaDefiner($tx, $id, $scopeId, $expectedStatus, $operationId, $targetStatus, $remoteReplayed, $remoteStatus, $resultJson, $errorCode)
                : $this->finalizeDirect($tx, $id, $scopeId, $expectedStatus, $operationId, $targetStatus, $remoteReplayed, $remoteStatus, $resultJson, $errorCode);
        };

        $res = $db->transactionLevel() === 0
            ? $db->transaction(static fn (ConnectionInterface $tx): CustodyFinalizeResult => $work($tx))
            : $work($db);

        if (! $res->isSucceeded()) {
            throw new CustodyCasConflictException(sprintf(
                'Remote custody CAS failed for effect "%s" (operation "%s", expected "%s", current "%s").',
                $id,
                $operationId,
                $expectedStatus,
                $res->currentStatus ?? '<missing>',
            ));
        }

        return $res;
    }

    /**
     * Runs the complete 3-phase flow: TX1 prepare -> Phase 2 remote call (tx=0) -> TX2 CAS finalize.
     *
     * @param  array<string, mixed>  $payload
     * @return array{record: CustodyEffectRecord, receipt: ?WireReceipt, finalize: CustodyFinalizeResult}
     */
    public function executeThreePhase(
        ConnectionInterface $db,
        RemoteCustodyTransportInterface $transport,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        array $payload,
        ?string $traceparent = null,
        string $initialStatus = 'pending_local',
        string $successStatus = 'mark_recorded',
        string $failureStatus = 'archive_failed',
    ): array {
        if ($db->transactionLevel() !== 0) {
            throw new OutboxIoInTransactionException(
                'RemoteCustodyEffectStore::executeThreePhase() requires transactionLevel() === 0.'
            );
        }

        $prepared = $this->prepareOperation(
            $db,
            $accountId,
            $scopeId,
            $effectKind,
            $idempotencyKey,
            $payload,
            $initialStatus,
        );
        $record = $prepared['record'];

        if ($record->status === $successStatus) {
            return [
                'record' => $record,
                'receipt' => null,
                'finalize' => new CustodyFinalizeResult(false, true, $record->status, $record->remoteReplayed),
            ];
        }

        $request = new RemoteCustodyRequest(
            accountId: $accountId,
            scopeId: $record->scopeId,
            intentKind: $effectKind,
            idempotencyKey: $idempotencyKey,
            operationId: $record->operationId,
            inputDigest: $record->inputDigest,
            canonicalPayloadJson: $prepared['canonicalPayloadJson'],
            traceparent: $traceparent,
        );

        $receipt = null;
        $targetStatus = 'uncertain';
        $remoteReplayed = false;
        $remoteStatus = null;
        $resultData = null;
        $errorCode = null;

        try {
            $receipt = $this->dispatchRemote($db, $transport, $request);
            $remoteReplayed = $receipt->replayed;
            $remoteStatus = $receipt->result->status;

            if ($receipt->result->outcome === WireOutcome::Applied) {
                $targetStatus = $successStatus;
                $resultData = $receipt->result->data !== null ? get_object_vars($receipt->result->data) : null;
            } elseif ($receipt->result->outcome === WireOutcome::Unknown
                || in_array($receipt->result->status, [408, 409, 429], true)
                || $receipt->result->status >= 500
            ) {
                // S05: Never clear custody on timeout / unknown / 409 / 5xx.
                $targetStatus = 'uncertain';
                $errorCode = is_string($receipt->result->problem->error_code ?? null)
                    ? $receipt->result->problem->error_code
                    : 'remote_outcome_uncertain';
            } else {
                $targetStatus = $failureStatus;
                $errorCode = is_string($receipt->result->problem->error_code ?? null)
                    ? $receipt->result->problem->error_code
                    : 'remote_rejected';
            }
        } catch (Throwable $e) {
            $targetStatus = 'uncertain';
            $errorCode = 'transport_exception';
        }

        $finalize = $this->finalizeCas(
            db: $db,
            id: $record->id,
            scopeId: $record->scopeId,
            expectedStatus: $record->status,
            operationId: $record->operationId,
            targetStatus: $targetStatus,
            remoteReplayed: $remoteReplayed,
            remoteStatus: $remoteStatus,
            resultData: $resultData,
            errorCode: $errorCode,
        );

        return [
            'record' => $record,
            'receipt' => $receipt,
            'finalize' => $finalize,
        ];
    }

    private function allocateViaDefiner(
        ConnectionInterface $tx,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        string $digest,
        string $initialStatus,
    ): CustodyEffectRecord {
        $qSchema = '"'.$this->schema.'"';
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();

        try {
            $row = $tx->selectOne(
                "SELECT * FROM {$qSchema}.allocate_effect_v1(
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS uuid),
                    CAST(? AS text),
                    CAST(? AS varchar(128)),
                    CAST(? AS uuid),
                    CAST(? AS varchar(96)),
                    CAST(? AS text)
                )",
                [$id, $accountId, $scopeId, $effectKind, $idempotencyKey, $operationId, $digest, $initialStatus],
                false,
            );
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'Effect scope mismatch')) {
                throw new CustodyCasConflictException($e->getMessage(), 0, $e);
            }
            if (str_contains($e->getMessage(), 'input_digest mismatch')) {
                throw new CustodyDigestMismatchException($e->getMessage(), 0, $e);
            }
            throw $e;
        }

        return self::hydrateEffect($row);
    }

    private function allocateDirect(
        ConnectionInterface $tx,
        string $accountId,
        ?string $scopeId,
        string $effectKind,
        string $idempotencyKey,
        string $digest,
        string $initialStatus,
    ): CustodyEffectRecord {
        $qTable = '"'.$this->schema.'"."'.$this->table.'"';
        $id = UuidV7::generate();
        $operationId = UuidV7::generate();
        $row = $tx->selectOne(
            "INSERT INTO {$qTable} (
                id, account_id, scope_id, effect_kind, idempotency_key, operation_id,
                input_digest, status, created_at, updated_at
            ) VALUES (
                CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), ?, ?, CAST(? AS uuid),
                ?, ?, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp()
            )
            ON CONFLICT (account_id, effect_kind, idempotency_key) DO NOTHING
            RETURNING *",
            [$id, $accountId, $scopeId, $effectKind, $idempotencyKey, $operationId, $digest, $initialStatus],
            false,
        );

        $row ??= $tx->selectOne(
            "SELECT * FROM {$qTable}
              WHERE account_id = CAST(? AS uuid)
                AND effect_kind = ?
                AND idempotency_key = ?
              FOR UPDATE",
            [$accountId, $effectKind, $idempotencyKey],
            false,
        );

        $record = self::hydrateEffect($row);
        if ($record->scopeId !== ($scopeId === null ? null : strtolower($scopeId))) {
            throw new CustodyCasConflictException(sprintf('Effect scope mismatch for idempotency_key "%s".', $idempotencyKey));
        }
        if (! hash_equals($record->inputDigest, $digest)) {
            throw new CustodyDigestMismatchException(sprintf(
                'Effect input_digest mismatch for idempotency_key "%s".',
                $idempotencyKey,
            ));
        }

        return $record;
    }

    private function finalizeViaDefiner(
        ConnectionInterface $tx,
        string $id,
        ?string $scopeId,
        string $expectedStatus,
        string $operationId,
        string $targetStatus,
        bool $remoteReplayed,
        ?int $remoteStatus,
        ?string $resultJson,
        ?string $errorCode,
    ): CustodyFinalizeResult {
        $qSchema = '"'.$this->schema.'"';
        $row = $tx->selectOne(
            "SELECT applied, already_finalized, current_status
               FROM {$qSchema}.finalize_effect_cas_v1(
                   CAST(? AS uuid),
                   CAST(? AS uuid),
                   CAST(? AS text),
                   CAST(? AS uuid),
                   CAST(? AS text),
                   CAST(? AS boolean),
                   CAST(? AS smallint),
                   CAST(? AS jsonb),
                   CAST(? AS text)
               )",
            [
                $id,
                $scopeId,
                $expectedStatus,
                $operationId,
                $targetStatus,
                $remoteReplayed ? 'true' : 'false',
                $remoteStatus,
                $resultJson,
                $errorCode,
            ],
            false,
        );

        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);

        return new CustodyFinalizeResult(
            applied: self::toBool($data['applied'] ?? false),
            alreadyFinalized: self::toBool($data['already_finalized'] ?? false),
            currentStatus: isset($data['current_status']) && is_string($data['current_status']) ? $data['current_status'] : null,
            remoteReplayed: $remoteReplayed,
        );
    }

    private function finalizeDirect(
        ConnectionInterface $tx,
        string $id,
        ?string $scopeId,
        string $expectedStatus,
        string $operationId,
        string $targetStatus,
        bool $remoteReplayed,
        ?int $remoteStatus,
        ?string $resultJson,
        ?string $errorCode,
    ): CustodyFinalizeResult {
        $qTable = '"'.$this->schema.'"."'.$this->table.'"';
        $locked = $tx->selectOne(
            "SELECT id, scope_id, status, operation_id, remote_replayed
               FROM {$qTable}
              WHERE id = CAST(? AS uuid)
                AND operation_id = CAST(? AS uuid)
              FOR UPDATE",
            [$id, $operationId],
            false,
        );

        if ($locked === null) {
            return new CustodyFinalizeResult(false, false, null, $remoteReplayed);
        }

        $data = is_array($locked) ? $locked : ($locked instanceof stdClass ? get_object_vars($locked) : []);
        $lockedScope = isset($data['scope_id']) && is_string($data['scope_id']) ? $data['scope_id'] : null;
        $currentStatus = (string) ($data['status'] ?? '');

        if ($lockedScope !== ($scopeId === null ? null : strtolower($scopeId))) {
            return new CustodyFinalizeResult(false, false, $currentStatus, $remoteReplayed);
        }

        if ($currentStatus === $expectedStatus) {
            $tx->update(
                "UPDATE {$qTable}
                    SET status = ?,
                        remote_replayed = (remote_replayed OR CAST(? AS boolean)),
                        remote_status = COALESCE(CAST(? AS smallint), remote_status),
                        result_json = COALESCE(CAST(? AS jsonb), result_json),
                        error_code = ?,
                        updated_at = pg_catalog.clock_timestamp(),
                        completed_at = CASE
                            WHEN ? IN ('mark_recorded', 'archive_completed', 'completed')
                                THEN COALESCE(completed_at, pg_catalog.clock_timestamp())
                            ELSE completed_at
                        END
                  WHERE id = CAST(? AS uuid)
                    AND scope_id IS NOT DISTINCT FROM CAST(? AS uuid)
                    AND status = ?
                    AND operation_id = CAST(? AS uuid)",
                [
                    $targetStatus,
                    $remoteReplayed ? 'true' : 'false',
                    $remoteStatus,
                    $resultJson,
                    $errorCode,
                    $targetStatus,
                    $id,
                    $scopeId,
                    $expectedStatus,
                    $operationId,
                ],
            );

            return new CustodyFinalizeResult(true, false, $targetStatus, $remoteReplayed);
        }

        if ($currentStatus === $targetStatus) {
            if ($remoteReplayed && ! self::toBool($data['remote_replayed'] ?? false)) {
                $tx->update(
                    "UPDATE {$qTable}
                        SET remote_replayed = true,
                            updated_at = pg_catalog.clock_timestamp()
                      WHERE id = CAST(? AS uuid)
                        AND operation_id = CAST(? AS uuid)",
                    [$id, $operationId],
                );
            }

            return new CustodyFinalizeResult(false, true, $currentStatus, $remoteReplayed);
        }

        return new CustodyFinalizeResult(false, false, $currentStatus, $remoteReplayed);
    }

    private static function hydrateEffect(mixed $row): CustodyEffectRecord
    {
        $data = is_array($row) ? $row : ($row instanceof stdClass ? get_object_vars($row) : []);
        if (! isset($data['id'], $data['operation_id'])) {
            throw new LogicException('Effect store did not return a valid CustodyEffectRecord.');
        }

        return new CustodyEffectRecord(
            id: (string) $data['id'],
            accountId: (string) $data['account_id'],
            scopeId: isset($data['scope_id']) && is_string($data['scope_id']) ? $data['scope_id'] : null,
            effectKind: (string) $data['effect_kind'],
            idempotencyKey: (string) $data['idempotency_key'],
            operationId: (string) $data['operation_id'],
            inputDigest: (string) $data['input_digest'],
            status: (string) $data['status'],
            remoteReplayed: self::toBool($data['remote_replayed'] ?? false),
            remoteStatus: isset($data['remote_status']) && is_numeric($data['remote_status']) ? (int) $data['remote_status'] : null,
        );
    }

    private static function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }
}
