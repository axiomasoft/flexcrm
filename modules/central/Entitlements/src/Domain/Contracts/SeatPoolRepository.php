<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Contracts;

/**
 * Persistence contract for `entitlements.cp_account_seat_pools` with canonical deadlock-free locking
 * (`ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C" FOR UPDATE`, `ADR-N20`, `ADR-N21`, `ADR-N39`).
 *
 * @phpstan-type AccountSeatPoolRecord array{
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
interface SeatPoolRepository
{
    /**
     * Executes `$callback` inside a single serialized Control Plane database transaction.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed;

    /**
     * Acquires `FOR UPDATE` row locks in canonical deadlock-free order:
     * `ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C"`.
     *
     * @param list<string> $slotKeys
     * @return array<string, AccountSeatPoolRecord> Keyed by `slot_key`
     */
    public function lockPoolsCanonical(string $accountId, array $slotKeys): array;

    /**
     * Locks all seat pools for `$accountId` in canonical `plan:base`-first order.
     *
     * @return array<string, AccountSeatPoolRecord> Keyed by `slot_key`
     */
    public function lockAllPoolsForAccountCanonical(string $accountId): array;

    /**
     * @return AccountSeatPoolRecord|null
     */
    public function findPool(string $accountId, string $slotKey): ?array;

    /**
     * @return array<string, AccountSeatPoolRecord> Keyed by `slot_key`
     */
    public function findAllPoolsForAccount(string $accountId): array;

    /**
     * Finds pools in `grace_over_quota` whose `grace_ends_at <= $asOfIso8601`.
     *
     * @return list<AccountSeatPoolRecord>
     */
    public function findDueGracePools(string $asOfIso8601, int $limit = 100): array;

    /**
     * @param AccountSeatPoolRecord $pool
     */
    public function upsertPool(array $pool): void;

    /**
     * Persists updated seat counters, grace metadata, state, and bumped `pool_epoch`.
     *
     * @return AccountSeatPoolRecord
     */
    public function savePoolState(
        string $poolId,
        int $purchasedSeats,
        int $assignedSeats,
        int $graceExcessSeats,
        string $poolState,
        ?string $graceStartedAt,
        ?string $graceEndsAt,
        int $poolEpoch,
    ): array;
}
