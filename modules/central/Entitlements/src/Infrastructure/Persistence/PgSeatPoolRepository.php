<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * PostgreSQL 19 repository for `entitlements.cp_account_seat_pools` on `control_plane` connection.
 *
 * Enforces canonical deadlock-free lock ordering:
 * `ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C" FOR UPDATE` (`ADR-N21`, `ADR-N39`).
 */
final readonly class PgSeatPoolRepository implements SeatPoolRepository
{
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

    public function lockPoolsCanonical(string $accountId, array $slotKeys): array
    {
        $uniqueSlots = array_values(array_unique($slotKeys));
        if ($uniqueSlots === []) {
            return [];
        }

        foreach ($uniqueSlots as $slot) {
            if (preg_match(AccountSeatPool::SLOT_PATTERN, $slot) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid seat pool slot_key "%s".', $slot));
            }
        }

        $pgArray = '{'.implode(',', array_map(static fn (string $s): string => '"'.$s.'"', $uniqueSlots)).'}';

        $rows = $this->db()->select(<<<'SQL'
            SELECT id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                   grace_started_at, grace_ends_at, pool_epoch, updated_at
              FROM entitlements.cp_account_seat_pools
             WHERE account_id = ?
               AND slot_key = ANY(?::text[])
             ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
               FOR UPDATE
            SQL, [$accountId, $pgArray]);

        $mapped = [];
        foreach ($rows as $row) {
            $record = $this->mapRow($row);
            $mapped[$record['slot_key']] = $record;
        }

        return $mapped;
    }

    public function lockAllPoolsForAccountCanonical(string $accountId): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                   grace_started_at, grace_ends_at, pool_epoch, updated_at
              FROM entitlements.cp_account_seat_pools
             WHERE account_id = ?
             ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
               FOR UPDATE
            SQL, [$accountId]);

        $mapped = [];
        foreach ($rows as $row) {
            $record = $this->mapRow($row);
            $mapped[$record['slot_key']] = $record;
        }

        return $mapped;
    }

    public function findPool(string $accountId, string $slotKey): ?array
    {
        $row = $this->db()->selectOne(<<<'SQL'
            SELECT id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                   grace_started_at, grace_ends_at, pool_epoch, updated_at
              FROM entitlements.cp_account_seat_pools
             WHERE account_id = ?
               AND slot_key = ?
             LIMIT 1
            SQL, [$accountId, $slotKey]);

        return is_object($row) ? $this->mapRow($row) : null;
    }

    public function findAllPoolsForAccount(string $accountId): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                   grace_started_at, grace_ends_at, pool_epoch, updated_at
              FROM entitlements.cp_account_seat_pools
             WHERE account_id = ?
             ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"
            SQL, [$accountId]);

        $mapped = [];
        foreach ($rows as $row) {
            $record = $this->mapRow($row);
            $mapped[$record['slot_key']] = $record;
        }

        return $mapped;
    }

    public function findDueGracePools(string $asOfIso8601, int $limit = 100): array
    {
        $rows = $this->db()->select(<<<'SQL'
            SELECT id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                   purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                   grace_started_at, grace_ends_at, pool_epoch, updated_at
              FROM entitlements.cp_account_seat_pools
             WHERE pool_state = 'grace_over_quota'
               AND grace_ends_at IS NOT NULL
               AND grace_ends_at <= ?::timestamptz
             ORDER BY grace_ends_at ASC, id ASC
             LIMIT ?
            SQL, [$asOfIso8601, max(1, $limit)]);

        return array_values(array_map($this->mapRow(...), $rows));
    }

    public function upsertPool(array $pool): void
    {
        $this->db()->statement(<<<'SQL'
            INSERT INTO entitlements.cp_account_seat_pools (
                id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                grace_started_at, grace_ends_at, pool_epoch, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, pg_catalog.clock_timestamp())
            ON CONFLICT (account_id, slot_key) DO UPDATE SET
                trf_space_id = EXCLUDED.trf_space_id,
                edition_code = EXCLUDED.edition_code,
                licensing_mode = EXCLUDED.licensing_mode,
                seat_dependency = EXCLUDED.seat_dependency,
                purchased_seats = EXCLUDED.purchased_seats,
                min_committed_seats = EXCLUDED.min_committed_seats,
                assigned_seats = EXCLUDED.assigned_seats,
                grace_excess_seats = EXCLUDED.grace_excess_seats,
                pool_state = EXCLUDED.pool_state,
                grace_started_at = EXCLUDED.grace_started_at,
                grace_ends_at = EXCLUDED.grace_ends_at,
                pool_epoch = EXCLUDED.pool_epoch,
                updated_at = pg_catalog.clock_timestamp()
            SQL, [
            $pool['id'],
            $pool['account_id'],
            $pool['trf_space_id'],
            $pool['slot_key'],
            $pool['edition_code'],
            $pool['licensing_mode'],
            $pool['seat_dependency'],
            $pool['purchased_seats'],
            $pool['min_committed_seats'],
            $pool['assigned_seats'],
            $pool['grace_excess_seats'],
            $pool['pool_state'],
            $pool['grace_started_at'],
            $pool['grace_ends_at'],
            $pool['pool_epoch'],
        ]);
    }

    public function savePoolState(
        string $poolId,
        int $purchasedSeats,
        int $assignedSeats,
        int $graceExcessSeats,
        string $poolState,
        ?string $graceStartedAt,
        ?string $graceEndsAt,
        int $poolEpoch,
    ): array {
        $row = $this->db()->selectOne(<<<'SQL'
            UPDATE entitlements.cp_account_seat_pools
               SET purchased_seats = ?,
                   assigned_seats = ?,
                   grace_excess_seats = ?,
                   pool_state = ?,
                   grace_started_at = ?,
                   grace_ends_at = ?,
                   pool_epoch = ?,
                   updated_at = pg_catalog.clock_timestamp()
             WHERE id = ?
            RETURNING id, account_id, trf_space_id, slot_key, edition_code, licensing_mode, seat_dependency,
                      purchased_seats, min_committed_seats, assigned_seats, grace_excess_seats, pool_state,
                      grace_started_at, grace_ends_at, pool_epoch, updated_at
            SQL, [
            $purchasedSeats,
            $assignedSeats,
            $graceExcessSeats,
            $poolState,
            $graceStartedAt,
            $graceEndsAt,
            $poolEpoch,
            $poolId,
        ]);

        if (!is_object($row)) {
            throw new RuntimeException(sprintf('Failed to update cp_account_seat_pools row "%s".', $poolId));
        }

        return $this->mapRow($row);
    }

    /**
     * @return array{
     *     id: string,
     *     account_id: string,
     *     trf_space_id: ?string,
     *     slot_key: string,
     *     edition_code: string,
     *     licensing_mode: string,
     *     seat_dependency: string,
     *     purchased_seats: int,
     *     min_committed_seats: int,
     *     assigned_seats: int,
     *     grace_excess_seats: int,
     *     pool_state: string,
     *     grace_started_at: ?string,
     *     grace_ends_at: ?string,
     *     pool_epoch: int,
     *     updated_at: string
     * }
     */
    private function mapRow(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'account_id' => (string) $row->account_id,
            'trf_space_id' => $row->trf_space_id !== null ? (string) $row->trf_space_id : null,
            'slot_key' => (string) $row->slot_key,
            'edition_code' => (string) $row->edition_code,
            'licensing_mode' => (string) $row->licensing_mode,
            'seat_dependency' => (string) $row->seat_dependency,
            'purchased_seats' => (int) $row->purchased_seats,
            'min_committed_seats' => (int) $row->min_committed_seats,
            'assigned_seats' => (int) $row->assigned_seats,
            'grace_excess_seats' => (int) $row->grace_excess_seats,
            'pool_state' => (string) $row->pool_state,
            'grace_started_at' => $row->grace_started_at !== null ? (string) $row->grace_started_at : null,
            'grace_ends_at' => $row->grace_ends_at !== null ? (string) $row->grace_ends_at : null,
            'pool_epoch' => (int) $row->pool_epoch,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    private function db(): ConnectionInterface
    {
        return ($this->connectionResolver)();
    }
}
