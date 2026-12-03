<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain\Contracts;

/**
 * Persistence contract for `entitlements.cp_seat_allocations` supporting native PG 19
 * `INSERT ... ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE RETURNING *`,
 * 30s `reserved_lease` custody, and ADR-N39 `pool_epoch`-bound Ed25519 `custody_proof`.
 *
 * @phpstan-type SeatAllocationRecord array{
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
interface SeatAllocationRepository
{
    /**
     * @return SeatAllocationRecord|null
     */
    public function findById(string $accountId, string $allocationId): ?array;

    /**
     * @return SeatAllocationRecord|null
     */
    public function findByIdempotencyKey(string $accountId, string $idempotencyKey): ?array;

    /**
     * Finds a live (`reserved_lease`, `active`, or `read_only_excess`) allocation for a pool and user.
     *
     * @return SeatAllocationRecord|null
     */
    public function findLiveByPoolAndUser(string $poolId, string $userId): ?array;

    /**
     * Lists all live allocations for a user within an account.
     *
     * @return list<SeatAllocationRecord>
     */
    public function findLiveForUser(string $accountId, string $userId): array;

    /**
     * Locks and returns all live allocations for `$poolId` ordered deterministically:
     * `ORDER BY is_pinned DESC, seat_ordinal ASC, id ASC FOR UPDATE`.
     *
     * @return list<SeatAllocationRecord>
     */
    public function findLiveForPoolOrderedForUpdate(string $poolId): array;

    /**
     * Returns all currently occupied `seat_ordinal` values in `$poolId` for live allocations.
     *
     * @return list<int>
     */
    public function findOccupiedOrdinalsForPool(string $poolId): array;

    /**
     * Idempotently inserts a `reserved_lease` row using PG 19 `ON CONFLICT DO SELECT FOR UPDATE RETURNING *`.
     *
     * @param SeatAllocationRecord $allocation
     * @return array{record: SeatAllocationRecord, inserted: bool}
     */
    public function insertReservedLeaseIdempotent(array $allocation): array;

    /**
     * Transitions `reserved_lease` -> `active` and clears `lease_expires_at`.
     *
     * @return SeatAllocationRecord|null
     */
    public function confirmLease(string $accountId, string $allocationId): ?array;

    /**
     * Marks an allocation as `released` with timestamp and reason.
     *
     * @return SeatAllocationRecord|null
     */
    public function markReleased(string $allocationId, string $reason, string $releasedAtIso8601): ?array;

    /**
     * Updates state, `pool_epoch`, `custody_proof`, and `signing_kid` for a live allocation.
     *
     * @return SeatAllocationRecord
     */
    public function updateStateAndProof(
        string $allocationId,
        string $state,
        int $poolEpoch,
        string $custodyProof,
        string $signingKid,
    ): array;

    /**
     * Updates `is_pinned` priority flag for Day 14 downgrade survival ranking.
     *
     * @return SeatAllocationRecord|null
     */
    public function setPinned(string $accountId, string $allocationId, bool $isPinned): ?array;

    /**
     * Finds expired `reserved_lease` rows (`state = 'reserved_lease' AND lease_expires_at <= $asOfIso8601`).
     *
     * @return list<SeatAllocationRecord>
     */
    public function findExpiredReservedLeases(string $asOfIso8601, int $limit = 200): array;
}
