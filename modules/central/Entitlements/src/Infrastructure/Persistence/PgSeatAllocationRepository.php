<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * PostgreSQL 19 repository for `entitlements.cp_seat_allocations` on `control_plane`.
 *
 * Uses native PG 19 `INSERT ... ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE RETURNING *`
 * for zero-XID-burn idempotent custody lease grants and deterministic `is_pinned DESC, seat_ordinal ASC, id ASC` ordering.
 */
final readonly class PgSeatAllocationRepository implements SeatAllocationRepository
{
    private const string SELECT_COLUMNS = <<<'SQL'
        id, pool_id, account_id, slot_key, user_id, seat_ordinal, state, is_pinned, pool_epoch,
        pg_catalog.encode(custody_proof, 'hex') AS custody_proof_hex,
        signing_kid, idempotency_key, lease_expires_at, assigned_by, released_at, release_reason,
        created_at, updated_at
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

    public function findById(string $accountId, string $allocationId): ?array
    {
        $row = $this->db()->selectOne(
            'SELECT '.self::SELECT_COLUMNS.' FROM entitlements.cp_seat_allocations WHERE account_id = ? AND id = ? LIMIT 1',
            [$accountId, $allocationId],
        );

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function findByIdempotencyKey(string $accountId, string $idempotencyKey): ?array
    {
        $row = $this->db()->selectOne(
            'SELECT '.self::SELECT_COLUMNS.' FROM entitlements.cp_seat_allocations WHERE account_id = ? AND idempotency_key = ? LIMIT 1',
            [$accountId, $idempotencyKey],
        );

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function findLiveByPoolAndUser(string $poolId, string $userId): ?array
    {
        $row = $this->db()->selectOne(
            'SELECT '.self::SELECT_COLUMNS."
               FROM entitlements.cp_seat_allocations
              WHERE pool_id = ?
                AND user_id = ?
                AND state IN ('reserved_lease', 'active', 'read_only_excess')
              LIMIT 1",
            [$poolId, $userId],
        );

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function findLiveForUser(string $accountId, string $userId): array
    {
        $rows = $this->db()->select(
            'SELECT '.self::SELECT_COLUMNS."
               FROM entitlements.cp_seat_allocations
              WHERE account_id = ?
                AND user_id = ?
                AND state IN ('reserved_lease', 'active', 'read_only_excess')
              ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE \"C\"",
            [$accountId, $userId],
        );

        return array_values(array_map($this->mapRow(...), $rows));
    }

    public function findLiveForPoolOrderedForUpdate(string $poolId): array
    {
        $rows = $this->db()->select(
            'SELECT '.self::SELECT_COLUMNS."
               FROM entitlements.cp_seat_allocations
              WHERE pool_id = ?
                AND state IN ('reserved_lease', 'active', 'read_only_excess')
              ORDER BY is_pinned DESC, seat_ordinal ASC, id ASC
                FOR UPDATE",
            [$poolId],
        );

        return array_values(array_map($this->mapRow(...), $rows));
    }

    public function findOccupiedOrdinalsForPool(string $poolId): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT seat_ordinal
              FROM entitlements.cp_seat_allocations
             WHERE pool_id = ?
               AND state IN ('reserved_lease', 'active', 'read_only_excess')
             ORDER BY seat_ordinal ASC
            SQL, [$poolId]);

        return array_values(array_map(static fn (object $row): int => (int) $row->seat_ordinal, $rows));
    }

    public function insertReservedLeaseIdempotent(array $allocation): array
    {
        $proofHex = bin2hex($allocation['custody_proof']);

        $row = $this->db()->selectOne(
            'INSERT INTO entitlements.cp_seat_allocations (
                id, pool_id, account_id, slot_key, user_id, seat_ordinal,
                state, is_pinned, pool_epoch, custody_proof, signing_kid,
                idempotency_key, lease_expires_at, assigned_by, created_at, updated_at
             ) VALUES (
                ?, ?, ?, ?, ?, ?,
                \'reserved_lease\', ?, ?, pg_catalog.decode(?, \'hex\'), ?,
                ?, ?, ?, ?, ?
             )
             ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE
             RETURNING '.self::SELECT_COLUMNS.', (id = ?::uuid) AS was_inserted',
            [
                $allocation['id'],
                $allocation['pool_id'],
                $allocation['account_id'],
                $allocation['slot_key'],
                $allocation['user_id'],
                $allocation['seat_ordinal'],
                $allocation['is_pinned'] ? 'true' : 'false',
                $allocation['pool_epoch'],
                $proofHex,
                $allocation['signing_kid'],
                $allocation['idempotency_key'],
                $allocation['lease_expires_at'],
                $allocation['assigned_by'],
                $allocation['created_at'],
                $allocation['updated_at'],
                $allocation['id'],
            ],
        );

        if (!is_object($row)) {
            throw new RuntimeException('Failed to insert or select idempotent cp_seat_allocations row.');
        }

        return [
            'record' => $this->mapRow($row),
            'inserted' => (bool) $row->was_inserted,
        ];
    }

    public function confirmLease(string $accountId, string $allocationId): ?array
    {
        $row = $this->db()->selectOne(
            'UPDATE entitlements.cp_seat_allocations
                SET state = \'active\',
                    lease_expires_at = NULL,
                    updated_at = pg_catalog.clock_timestamp()
              WHERE account_id = ?
                AND id = ?
                AND state = \'reserved_lease\'
          RETURNING '.self::SELECT_COLUMNS,
            [$accountId, $allocationId],
        );

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function markReleased(string $allocationId, string $reason, string $releasedAtIso8601): ?array
    {
        $row = $this->db()->selectOne(
            'UPDATE entitlements.cp_seat_allocations
                SET state = \'released\',
                    lease_expires_at = NULL,
                    released_at = ?::timestamptz,
                    release_reason = ?,
                    updated_at = pg_catalog.clock_timestamp()
              WHERE id = ?
                AND state IN (\'reserved_lease\', \'active\', \'read_only_excess\')
          RETURNING '.self::SELECT_COLUMNS,
            [$releasedAtIso8601, $reason, $allocationId],
        );

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function updateStateAndProof(
        string $allocationId,
        string $state,
        int $poolEpoch,
        string $custodyProof,
        string $signingKid,
    ): array {
        $row = $this->db()->selectOne(
            'UPDATE entitlements.cp_seat_allocations
                SET state = ?,
                    pool_epoch = ?,
                    custody_proof = pg_catalog.decode(?, \'hex\'),
                    signing_kid = ?,
                    updated_at = pg_catalog.clock_timestamp()
              WHERE id = ?
          RETURNING '.self::SELECT_COLUMNS,
            [$state, $poolEpoch, bin2hex($custodyProof), $signingKid, $allocationId],
        );

        if (!is_object($row)) {
            throw new RuntimeException(sprintf('Failed to update proof/state for cp_seat_allocations "%s".', $allocationId));
        }

        return $this->mapRow($row);
    }

    public function setPinned(string $accountId, string $allocationId, bool $isPinned): ?array
    {
        $row = $this->db()->selectOne(
            'UPDATE entitlements.cp_seat_allocations
                SET is_pinned = ?,
                    updated_at = pg_catalog.clock_timestamp()
              WHERE account_id = ?
                AND id = ?
                AND state IN (\'reserved_lease\', \'active\', \'read_only_excess\')
          RETURNING '.self::SELECT_COLUMNS,
            [$isPinned ? 'true' : 'false', $accountId, $allocationId],
        );

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function findExpiredReservedLeases(string $asOfIso8601, int $limit = 200): array
    {
        $rows = $this->db()->select(
            'SELECT '.self::SELECT_COLUMNS."
               FROM entitlements.cp_seat_allocations
              WHERE state = 'reserved_lease'
                AND lease_expires_at IS NOT NULL
                AND lease_expires_at <= ?::timestamptz
              ORDER BY lease_expires_at ASC, id ASC
              LIMIT ?",
            [$asOfIso8601, max(1, $limit)],
        );

        return array_values(array_map($this->mapRow(...), $rows));
    }

    /**
     * @return array{
     *     id: string,
     *     pool_id: string,
     *     account_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     state: string,
     *     is_pinned: bool,
     *     pool_epoch: int,
     *     custody_proof: string,
     *     signing_kid: string,
     *     idempotency_key: string,
     *     lease_expires_at: ?string,
     *     assigned_by: string,
     *     released_at: ?string,
     *     release_reason: ?string,
     *     created_at: string,
     *     updated_at: string
     * }
     */
    private function mapRow(object $row): array
    {
        $proofBin = hex2bin((string) $row->custody_proof_hex);
        if (!is_string($proofBin)) {
            throw new RuntimeException('Corrupted custody_proof_hex returned from PostgreSQL.');
        }

        return [
            'id' => (string) $row->id,
            'pool_id' => (string) $row->pool_id,
            'account_id' => (string) $row->account_id,
            'slot_key' => (string) $row->slot_key,
            'user_id' => (string) $row->user_id,
            'seat_ordinal' => (int) $row->seat_ordinal,
            'state' => (string) $row->state,
            'is_pinned' => (bool) $row->is_pinned,
            'pool_epoch' => (int) $row->pool_epoch,
            'custody_proof' => $proofBin,
            'signing_kid' => (string) $row->signing_kid,
            'idempotency_key' => (string) $row->idempotency_key,
            'lease_expires_at' => $row->lease_expires_at !== null ? (string) $row->lease_expires_at : null,
            'assigned_by' => (string) $row->assigned_by,
            'released_at' => $row->released_at !== null ? (string) $row->released_at : null,
            'release_reason' => $row->release_reason !== null ? (string) $row->release_reason : null,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    private function db(): ConnectionInterface
    {
        return ($this->connectionResolver)();
    }
}
