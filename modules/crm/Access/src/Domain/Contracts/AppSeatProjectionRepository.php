<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

/**
 * Persistence contract for the single Tenant Plane seat registry (`CF-11`, `ADR-N20`, `ADR-N39`):
 * `access.acc_seat_pool_caps`, `access.acc_app_seat_assignments`, and `access.acc_seat_mutation_outbox`.
 *
 * @phpstan-type SeatPoolCapRecord array{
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
 * @phpstan-type AppSeatAssignmentRecord array{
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
 * @phpstan-type SeatMutationOutboxRecord array{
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
interface AppSeatProjectionRepository
{
    /**
     * Executes `$callback` inside a single tenant database transaction (`Tx1`).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed;

    /**
     * Reports current DB transaction nesting depth for strict `S04` (`Tx0` / `Tx0-post`) guards.
     */
    public function transactionLevel(): int;

    /**
     * @param SeatPoolCapRecord $cap
     */
    public function upsertPoolCap(array $cap): void;

    /**
     * @return SeatPoolCapRecord|null
     */
    public function findPoolCap(string $accountId, string $slotKey): ?array;

    /**
     * @return array<string, SeatPoolCapRecord> Keyed by `slot_key`
     */
    public function findAllPoolCaps(string $accountId): array;

    /**
     * Finds a live (`active` or `read_only_excess`) tenant seat assignment.
     *
     * @return AppSeatAssignmentRecord|null
     */
    public function findLiveAssignment(string $accountId, string $userId, string $slotKey): ?array;

    /**
     * @return list<AppSeatAssignmentRecord>
     */
    public function findLiveAssignmentsForSlot(string $accountId, string $slotKey): array;

    /**
     * @param AppSeatAssignmentRecord $assignment
     */
    public function upsertAssignment(array $assignment): void;

    /**
     * Updates status, `pool_epoch`, `custody_proof` (64 raw bytes), and `signing_kid`
     * when Control Plane re-issues proofs on epoch bump or Day 14 downgrade.
     */
    public function updateAssignmentProofAndStatus(
        string $accountId,
        string $cpAllocationId,
        string $status,
        int $poolEpoch,
        string $custodyProof,
        string $signingKid,
    ): void;

    /**
     * Marks a user's live seat in `$slotKey` as `revoked` (preserving auditability while freeing the unique index).
     *
     * @return AppSeatAssignmentRecord|null
     */
    public function revokeAssignment(string $accountId, string $userId, string $slotKey, string $revokedAtIso8601): ?array;

    /**
     * Revokes an assignment by its Control Plane allocation ID (e.g. reconciler rollback).
     */
    public function revokeAssignmentByAllocationId(string $accountId, string $cpAllocationId, string $revokedAtIso8601): void;

    /**
     * Writes a durable post-commit outbox intent inside `Tx1` keyed by `operation_id` (`S04`/`S05`).
     *
     * @param SeatMutationOutboxRecord $intent
     */
    public function recordOutboxIntent(array $intent): void;

    /**
     * @return list<SeatMutationOutboxRecord>
     */
    public function findPendingOutboxIntents(string $accountId, int $limit = 100): array;

    /**
     * Marks a durable outbox intent as dispatched after `Tx0-post` Wire confirmation succeeds.
     */
    public function markOutboxDispatched(string $accountId, string $operationId, string $dispatchedAtIso8601): void;
}
