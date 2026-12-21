<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * PostgreSQL 19 repository for the single tenant seat registry (`CF-11`, `ADR-N20`, `ADR-N39`):
 * `access.acc_seat_pool_caps`, `access.acc_app_seat_assignments`, and `access.acc_seat_mutation_outbox`.
 */
final readonly class PgAppSeatProjectionRepository implements AppSeatProjectionRepository
{
    private const string SEAT_COLUMNS = <<<'SQL'
        id, account_id, cp_allocation_id, slot_key, user_id, seat_ordinal, status, is_pinned,
        pg_catalog.encode(custody_proof, 'hex') AS custody_proof_hex,
        signing_kid, pool_epoch, assigned_by, assigned_at, revoked_at, updated_at
        SQL;

    /** @var Closure(): ConnectionInterface */
    private Closure $connectionResolver;

    /**
     * @param ConnectionInterface|Closure(): ConnectionInterface $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connectionResolver = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function transaction(callable $callback): mixed
    {
        return $this->db()->transaction(static fn (): mixed => $callback());
    }

    public function transactionLevel(): int
    {
        return $this->db()->transactionLevel();
    }

    public function upsertPoolCap(array $cap): void
    {
        $this->db()->statement(<<<'SQL'
            INSERT INTO access.acc_seat_pool_caps (
                account_id, slot_key, edition_code, licensing_mode, seat_dependency,
                purchased_seats, assigned_seats, grace_excess_seats, pool_state, grace_ends_at,
                pool_epoch, policy_epoch, snapshot_revision, synced_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (account_id, slot_key) DO UPDATE SET
                edition_code = EXCLUDED.edition_code,
                licensing_mode = EXCLUDED.licensing_mode,
                seat_dependency = EXCLUDED.seat_dependency,
                purchased_seats = EXCLUDED.purchased_seats,
                assigned_seats = EXCLUDED.assigned_seats,
                grace_excess_seats = EXCLUDED.grace_excess_seats,
                pool_state = EXCLUDED.pool_state,
                grace_ends_at = EXCLUDED.grace_ends_at,
                pool_epoch = GREATEST(access.acc_seat_pool_caps.pool_epoch, EXCLUDED.pool_epoch),
                policy_epoch = GREATEST(access.acc_seat_pool_caps.policy_epoch, EXCLUDED.policy_epoch),
                snapshot_revision = GREATEST(access.acc_seat_pool_caps.snapshot_revision, EXCLUDED.snapshot_revision),
                synced_at = EXCLUDED.synced_at
            SQL, [
            $cap['account_id'],
            $cap['slot_key'],
            $cap['edition_code'],
            $cap['licensing_mode'],
            $cap['seat_dependency'],
            $cap['purchased_seats'],
            $cap['assigned_seats'],
            $cap['grace_excess_seats'],
            $cap['pool_state'],
            $cap['grace_ends_at'],
            $cap['pool_epoch'],
            $cap['policy_epoch'],
            $cap['snapshot_revision'],
            $cap['synced_at'],
        ]);
    }

    public function findPoolCap(string $accountId, string $slotKey): ?array
    {
        $row = $this->db()->selectOne(<<<'SQL'
            SELECT account_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, assigned_seats, grace_excess_seats, pool_state, grace_ends_at,
                   pool_epoch, policy_epoch, snapshot_revision, synced_at
              FROM access.acc_seat_pool_caps
             WHERE account_id = ?
               AND slot_key = ?
             LIMIT 1
            SQL, [$accountId, $slotKey]);

        return is_object($row) ? $this->mapCapRow($row) : null;
    }

    public function findAllPoolCaps(string $accountId): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT account_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, assigned_seats, grace_excess_seats, pool_state, grace_ends_at,
                   pool_epoch, policy_epoch, snapshot_revision, synced_at
              FROM access.acc_seat_pool_caps
             WHERE account_id = ?
             ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
            SQL, [$accountId]);

        $mapped = [];
        foreach ($rows as $row) {
            $cap = $this->mapCapRow($row);
            $mapped[$cap['slot_key']] = $cap;
        }

        return $mapped;
    }

    public function findLiveAssignment(string $accountId, string $userId, string $slotKey): ?array
    {
        $sql = 'SELECT '.self::SEAT_COLUMNS."
               FROM access.acc_app_seat_assignments
              WHERE account_id = ?
                AND user_id = ?
                AND slot_key = ?
                AND status IN ('active', 'read_only_excess')
              LIMIT 1";
        $db = $this->db();
        if ($db->transactionLevel() === 0) {
            $row = $db->transaction(static function () use ($db, $sql, $accountId, $userId, $slotKey): mixed {
                $db->select("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$accountId]);

                return $db->selectOne($sql, [$accountId, $userId, $slotKey]);
            });
        } else {
            $row = $db->selectOne($sql, [$accountId, $userId, $slotKey]);
        }

        return is_object($row) ? $this->mapSeatRow($row) : null;
    }

    public function findLiveAssignmentsForSlot(string $accountId, string $slotKey): array
    {
        $rows = $this->db()->select(
            'SELECT '.self::SEAT_COLUMNS."
               FROM access.acc_app_seat_assignments
              WHERE account_id = ?
                AND slot_key = ?
                AND status IN ('active', 'read_only_excess')
              ORDER BY is_pinned DESC, seat_ordinal ASC, id ASC",
            [$accountId, $slotKey],
        );

        return array_values(array_map($this->mapSeatRow(...), $rows));
    }

    public function upsertAssignment(array $assignment): void
    {
        $this->db()->statement(<<<'SQL'
            INSERT INTO access.acc_app_seat_assignments (
                id, account_id, cp_allocation_id, slot_key, user_id, seat_ordinal,
                status, is_pinned, custody_proof, signing_kid, pool_epoch,
                assigned_by, assigned_at, revoked_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, pg_catalog.decode(?, 'hex'), ?, ?,
                ?, ?, ?, ?
            )
            ON CONFLICT (account_id, cp_allocation_id) DO UPDATE SET
                seat_ordinal = EXCLUDED.seat_ordinal,
                status = EXCLUDED.status,
                is_pinned = EXCLUDED.is_pinned,
                custody_proof = EXCLUDED.custody_proof,
                signing_kid = EXCLUDED.signing_kid,
                pool_epoch = EXCLUDED.pool_epoch,
                revoked_at = EXCLUDED.revoked_at,
                updated_at = EXCLUDED.updated_at
            SQL, [
            $assignment['id'],
            $assignment['account_id'],
            $assignment['cp_allocation_id'],
            $assignment['slot_key'],
            $assignment['user_id'],
            $assignment['seat_ordinal'],
            $assignment['status'],
            $assignment['is_pinned'] ? 'true' : 'false',
            bin2hex($assignment['custody_proof']),
            $assignment['signing_kid'],
            $assignment['pool_epoch'],
            $assignment['assigned_by'],
            $assignment['assigned_at'],
            $assignment['revoked_at'],
            $assignment['updated_at'],
        ]);
    }

    public function updateAssignmentProofAndStatus(
        string $accountId,
        string $cpAllocationId,
        string $status,
        int $poolEpoch,
        string $custodyProof,
        string $signingKid,
    ): void {
        $this->db()->statement(<<<'SQL'
            UPDATE access.acc_app_seat_assignments
               SET status = ?,
                   pool_epoch = ?,
                   custody_proof = pg_catalog.decode(?, 'hex'),
                   signing_kid = ?,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE account_id = ?
               AND cp_allocation_id = ?
            SQL, [
            $status,
            $poolEpoch,
            bin2hex($custodyProof),
            $signingKid,
            $accountId,
            $cpAllocationId,
        ]);
    }

    public function revokeAssignment(string $accountId, string $userId, string $slotKey, string $revokedAtIso8601): ?array
    {
        $row = $this->db()->selectOne(
            'UPDATE access.acc_app_seat_assignments
                SET status = \'revoked\',
                    revoked_at = ?::timestamptz,
                    updated_at = pg_catalog.clock_timestamp()
              WHERE account_id = ?
                AND user_id = ?
                AND slot_key = ?
                AND status IN (\'active\', \'read_only_excess\')
          RETURNING '.self::SEAT_COLUMNS,
            [$revokedAtIso8601, $accountId, $userId, $slotKey],
        );

        return is_object($row) ? $this->mapSeatRow($row) : null;
    }

    public function revokeAssignmentByAllocationId(string $accountId, string $cpAllocationId, string $revokedAtIso8601): void
    {
        $this->db()->statement(<<<'SQL'
            UPDATE access.acc_app_seat_assignments
               SET status = 'revoked',
                   revoked_at = ?::timestamptz,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE account_id = ?
               AND cp_allocation_id = ?
               AND status IN ('active', 'read_only_excess')
            SQL, [$revokedAtIso8601, $accountId, $cpAllocationId]);
    }

    public function recordOutboxIntent(array $intent): void
    {
        $this->db()->statement(<<<'SQL'
            INSERT INTO access.acc_seat_mutation_outbox (
                account_id, id, operation_id, event_type, cp_allocation_id,
                slot_key, pool_epoch, payload, created_at, dispatched_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
            ON CONFLICT (account_id, operation_id) DO NOTHING
            SQL, [
            $intent['account_id'],
            $intent['id'],
            $intent['operation_id'],
            $intent['event_type'],
            $intent['cp_allocation_id'],
            $intent['slot_key'],
            $intent['pool_epoch'],
            json_encode($intent['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $intent['created_at'],
            $intent['dispatched_at'],
        ]);
    }

    public function findPendingOutboxIntents(string $accountId, int $limit = 100): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT account_id, id, operation_id, event_type, cp_allocation_id,
                   slot_key, pool_epoch, payload::text AS payload_text, created_at, dispatched_at
              FROM access.acc_seat_mutation_outbox
             WHERE account_id = ?
               AND dispatched_at IS NULL
             ORDER BY created_at ASC, id ASC
             LIMIT ?
            SQL, [$accountId, max(1, $limit)]);

        return array_values(array_map($this->mapOutboxRow(...), $rows));
    }

    public function markOutboxDispatched(string $accountId, string $operationId, string $dispatchedAtIso8601): void
    {
        $this->db()->statement(<<<'SQL'
            UPDATE access.acc_seat_mutation_outbox
               SET dispatched_at = ?::timestamptz
             WHERE account_id = ?
               AND operation_id = ?
               AND dispatched_at IS NULL
            SQL, [$dispatchedAtIso8601, $accountId, $operationId]);
    }

    /**
     * @return array{
     *     account_id: string,
     *     slot_key: string,
     *     edition_code: string,
     *     licensing_mode: string,
     *     seat_dependency: string,
     *     purchased_seats: int,
     *     assigned_seats: int,
     *     grace_excess_seats: int,
     *     pool_state: string,
     *     grace_ends_at: ?string,
     *     pool_epoch: int,
     *     policy_epoch: int,
     *     snapshot_revision: int,
     *     synced_at: string
     * }
     */
    private function mapCapRow(object $row): array
    {
        return [
            'account_id' => (string) $row->account_id,
            'slot_key' => (string) $row->slot_key,
            'edition_code' => (string) $row->edition_code,
            'licensing_mode' => (string) $row->licensing_mode,
            'seat_dependency' => (string) $row->seat_dependency,
            'purchased_seats' => (int) $row->purchased_seats,
            'assigned_seats' => (int) $row->assigned_seats,
            'grace_excess_seats' => (int) $row->grace_excess_seats,
            'pool_state' => (string) $row->pool_state,
            'grace_ends_at' => $row->grace_ends_at !== null ? (string) $row->grace_ends_at : null,
            'pool_epoch' => (int) $row->pool_epoch,
            'policy_epoch' => (int) $row->policy_epoch,
            'snapshot_revision' => (int) $row->snapshot_revision,
            'synced_at' => (string) $row->synced_at,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     account_id: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     status: string,
     *     is_pinned: bool,
     *     custody_proof: string,
     *     signing_kid: string,
     *     pool_epoch: int,
     *     assigned_by: string,
     *     assigned_at: string,
     *     revoked_at: ?string,
     *     updated_at: string
     * }
     */
    private function mapSeatRow(object $row): array
    {
        $proofBin = hex2bin((string) $row->custody_proof_hex);
        if (!is_string($proofBin)) {
            throw new RuntimeException('Corrupted custody_proof_hex returned from acc_app_seat_assignments.');
        }

        return [
            'id' => (string) $row->id,
            'account_id' => (string) $row->account_id,
            'cp_allocation_id' => (string) $row->cp_allocation_id,
            'slot_key' => (string) $row->slot_key,
            'user_id' => (string) $row->user_id,
            'seat_ordinal' => (int) $row->seat_ordinal,
            'status' => (string) $row->status,
            'is_pinned' => (bool) $row->is_pinned,
            'custody_proof' => $proofBin,
            'signing_kid' => (string) $row->signing_kid,
            'pool_epoch' => (int) $row->pool_epoch,
            'assigned_by' => (string) $row->assigned_by,
            'assigned_at' => (string) $row->assigned_at,
            'revoked_at' => $row->revoked_at !== null ? (string) $row->revoked_at : null,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    /**
     * @return array{
     *     account_id: string,
     *     id: string,
     *     operation_id: string,
     *     event_type: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     pool_epoch: int,
     *     payload: array<string, mixed>,
     *     created_at: string,
     *     dispatched_at: ?string
     * }
     */
    private function mapOutboxRow(object $row): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $row->payload_text, true, 512, JSON_THROW_ON_ERROR);

        return [
            'account_id' => (string) $row->account_id,
            'id' => (string) $row->id,
            'operation_id' => (string) $row->operation_id,
            'event_type' => (string) $row->event_type,
            'cp_allocation_id' => (string) $row->cp_allocation_id,
            'slot_key' => (string) $row->slot_key,
            'pool_epoch' => (int) $row->pool_epoch,
            'payload' => $payload,
            'created_at' => (string) $row->created_at,
            'dispatched_at' => $row->dispatched_at !== null ? (string) $row->dispatched_at : null,
        ];
    }

    private function db(): ConnectionInterface
    {
        return ($this->connectionResolver)();
    }
}
