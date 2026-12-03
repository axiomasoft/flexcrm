<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Domain\Entities\SeatAllocation;

/**
 * Authoritative Control Plane seat allocator (`ADR-N20`, `ADR-N21`, `ADR-N23`, `ADR-N39`).
 *
 * Guarantees:
 * - Zero deadlocks (`40P01`) via canonical lock order `ORDER BY (slot_key <> 'plan:base'), slot_key COLLATE "C" FOR UPDATE`.
 * - Zero oversell under high concurrency (`20` racing requests on `10` seats -> exactly `10` granted, `10` rejected `402`).
 * - Atomic `transferAppSeat` at `10/10` preserving `seat_ordinal` with `0 ms` `9/10` window.
 * - No 2PC (`S04`/`S05`): issues 30s `reserved_lease` confirmed asynchronously after Tenant Plane `Tx1` commit.
 * - ADR-N39 `pool_epoch`-bound `custody_proof` v2: every pool mutation increments `pool_epoch` and re-signs all live seats
 *   so released/transferred-away rows can never be replayed.
 *
 * @phpstan-import-type AccountSeatPoolRecord from SeatPoolRepository
 * @phpstan-import-type SeatAllocationRecord from SeatAllocationRepository
 */
final readonly class ControlPlaneSeatAllocator
{
    public const int DEFAULT_LEASE_TTL_SECONDS = 30;
    public const string BASE_SLOT_KEY = 'plan:base';

    /**
     * @param Closure(): string $secretKeyProvider Returns 64-byte Ed25519 secret key for `$signingKid`
     * @param ?Closure(): DateTimeImmutable $clock Optional deterministic UTC clock for tests
     */
    public function __construct(
        private SeatPoolRepository $pools,
        private SeatAllocationRepository $allocations,
        private Ed25519SnapshotSigner $signer,
        private string $signingKid,
        private Closure $secretKeyProvider,
        private ?Closure $clock = null,
        private int $leaseTtlSeconds = self::DEFAULT_LEASE_TTL_SECONDS,
    ) {}

    /**
     * Assigns a `plan:base` seat to `$userId` with 30s `reserved_lease`.
     *
     * @return array{
     *     allocation: SeatAllocationRecord,
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>,
     *     lease_ttl_seconds: int,
     *     idempotent_replay: bool
     * }
     */
    #[\NoDiscard]
    public function assignBaseSeat(
        string $accountId,
        string $userId,
        string $actorId,
        string $idempotencyKey,
    ): array {
        return $this->assignAppSeat($accountId, $userId, self::BASE_SLOT_KEY, $actorId, $idempotencyKey);
    }

    /**
     * Serialized custody seat grant (`plan:base` or `app:<slug>`) using PG 19
     * `INSERT ... ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE RETURNING *`.
     *
     * @return array{
     *     allocation: SeatAllocationRecord,
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>,
     *     lease_ttl_seconds: int,
     *     idempotent_replay: bool
     * }
     */
    #[\NoDiscard]
    public function assignAppSeat(
        string $accountId,
        string $userId,
        string $appSlot,
        string $actorId,
        string $idempotencyKey,
    ): array {
        $this->assertValidSlotKey($appSlot);
        $this->assertValidIdempotencyKey($idempotencyKey);

        return $this->pools->transaction(function () use ($accountId, $userId, $appSlot, $actorId, $idempotencyKey): array {
            $lockSlots = $appSlot === self::BASE_SLOT_KEY
                ? [self::BASE_SLOT_KEY]
                : [self::BASE_SLOT_KEY, $appSlot];

            $locked = $this->pools->lockPoolsCanonical($accountId, $lockSlots);
            $poolRecord = $locked[$appSlot] ?? null;
            if ($poolRecord === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_pool_not_found',
                    detail: sprintf('No seat pool configured for slot "%s".', $appSlot),
                    context: ['slot_key' => $appSlot],
                );
            }

            // Idempotent replay before capacity check so retried caller succeeds even when pool is full.
            $existingByKey = $this->allocations->findByIdempotencyKey($accountId, $idempotencyKey);
            if ($existingByKey !== null) {
                if ($existingByKey['slot_key'] !== $appSlot || $existingByKey['user_id'] !== $userId) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entitlements.idempotency_key_conflict',
                        detail: 'Idempotency key was already used for a different user or slot.',
                    );
                }

                return [
                    'allocation' => $existingByKey,
                    'pool' => $poolRecord,
                    'reissued_allocations' => $this->allocations->findLiveForPoolOrderedForUpdate($poolRecord['id']),
                    'lease_ttl_seconds' => $this->leaseTtlSeconds,
                    'idempotent_replay' => true,
                ];
            }

            $pool = AccountSeatPool::fromRecord($poolRecord);

            $existingLive = $this->allocations->findLiveByPoolAndUser($pool->id, $userId);
            if ($existingLive !== null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.seat_already_assigned',
                    detail: sprintf('User already holds a live seat in slot "%s".', $appSlot),
                    context: ['slot_key' => $appSlot],
                );
            }

            if (!$pool->isAssignable()) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.pool_not_active_for_assignment',
                    detail: sprintf('Seat pool "%s" in state "%s" does not accept new assignments.', $appSlot, $pool->poolState),
                    context: ['slot_key' => $appSlot, 'pool_state' => $pool->poolState],
                );
            }

            if (!$pool->hasAvailableCapacity()) {
                throw new DomainProblem(
                    category: ProblemCategory::EntitlementRequired,
                    errorCode: 'entitlements.seat_pool_exhausted',
                    detail: sprintf('Seat pool "%s" is exhausted (%d/%d).', $appSlot, $pool->assignedSeats, $pool->purchasedSeats),
                    context: [
                        'slot_key' => $appSlot,
                        'purchased_seats' => $pool->purchasedSeats,
                        'assigned_seats' => $pool->assignedSeats,
                        'can_transfer' => true,
                    ],
                    httpStatusOverride: 402,
                );
            }

            if ($pool->requiresBaseSeat()) {
                $basePoolRecord = $locked[self::BASE_SLOT_KEY] ?? null;
                $baseAlloc = $basePoolRecord !== null
                    ? $this->allocations->findLiveByPoolAndUser($basePoolRecord['id'], $userId)
                    : null;

                if (
                    $baseAlloc === null
                    || !in_array($baseAlloc['state'], [SeatAllocation::STATE_ACTIVE, SeatAllocation::STATE_RESERVED_LEASE], true)
                ) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entitlements.base_seat_required_first',
                        detail: sprintf('Slot "%s" requires an active plan:base seat first.', $appSlot),
                        context: ['slot_key' => $appSlot],
                    );
                }
            }

            $occupied = $this->allocations->findOccupiedOrdinalsForPool($pool->id);
            $seatOrdinal = $this->nextFreeOrdinal($occupied);

            $now = $this->nowUtc();
            $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
            $leaseExpiresIso = $now->modify(sprintf('+%d seconds', $this->leaseTtlSeconds))->format('Y-m-d\TH:i:s.u\Z');
            $newEpoch = $pool->poolEpoch + 1;
            $newAssigned = $pool->assignedSeats + 1;
            $allocationId = UuidV7::generate();

            $secretKey = ($this->secretKeyProvider)();
            $custodyProof = $this->signer->signCustodyProof(
                accountId: $accountId,
                slotKey: $appSlot,
                userId: $userId,
                assignmentId: $allocationId,
                poolEpoch: $newEpoch,
                secretKey: $secretKey,
            );

            $updatedPool = $this->pools->savePoolState(
                poolId: $pool->id,
                purchasedSeats: $pool->purchasedSeats,
                assignedSeats: $newAssigned,
                graceExcessSeats: $pool->graceExcessSeats,
                poolState: $pool->poolState,
                graceStartedAt: $pool->graceStartedAt,
                graceEndsAt: $pool->graceEndsAt,
                poolEpoch: $newEpoch,
            );

            $insertResult = $this->allocations->insertReservedLeaseIdempotent([
                'id' => $allocationId,
                'pool_id' => $pool->id,
                'account_id' => $accountId,
                'slot_key' => $appSlot,
                'user_id' => $userId,
                'seat_ordinal' => $seatOrdinal,
                'state' => SeatAllocation::STATE_RESERVED_LEASE,
                'is_pinned' => false,
                'pool_epoch' => $newEpoch,
                'custody_proof' => $custodyProof,
                'signing_kid' => $this->signingKid,
                'idempotency_key' => $idempotencyKey,
                'lease_expires_at' => $leaseExpiresIso,
                'assigned_by' => $actorId,
                'released_at' => null,
                'release_reason' => null,
                'created_at' => $nowIso,
                'updated_at' => $nowIso,
            ]);

            $reissued = $this->reissueLiveProofsForPool($pool->id, $newEpoch, $secretKey);

            return [
                'allocation' => $insertResult['record'],
                'pool' => $updatedPool,
                'reissued_allocations' => $reissued,
                'lease_ttl_seconds' => $this->leaseTtlSeconds,
                'idempotent_replay' => !$insertResult['inserted'],
            ];
        });
    }

    /**
     * Atomically transfers a seat from `$fromUserId` to `$toUserId` even at `10/10` saturation:
     * preserves `seat_ordinal = K`, keeps `assigned_seats` unchanged (`0 ms` window of `9/10`),
     * increments `pool_epoch` and re-signs live proofs so `$fromUserId`'s old proof can never be replayed.
     *
     * @return array{
     *     allocation: SeatAllocationRecord,
     *     released_allocation: SeatAllocationRecord,
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>,
     *     transferred_ordinal: int,
     *     lease_ttl_seconds: int,
     *     idempotent_replay: bool
     * }
     */
    #[\NoDiscard]
    public function transferAppSeat(
        string $accountId,
        string $fromUserId,
        string $toUserId,
        string $appSlot,
        string $actorId,
        string $idempotencyKey,
    ): array {
        $this->assertValidSlotKey($appSlot);
        $this->assertValidIdempotencyKey($idempotencyKey);

        if ($fromUserId === $toUserId) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.transfer_same_user',
                detail: 'Cannot transfer a seat to the same user.',
            );
        }

        return $this->pools->transaction(function () use ($accountId, $fromUserId, $toUserId, $appSlot, $actorId, $idempotencyKey): array {
            $lockSlots = $appSlot === self::BASE_SLOT_KEY
                ? [self::BASE_SLOT_KEY]
                : [self::BASE_SLOT_KEY, $appSlot];

            $locked = $this->pools->lockPoolsCanonical($accountId, $lockSlots);
            $poolRecord = $locked[$appSlot] ?? null;
            if ($poolRecord === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_pool_not_found',
                    detail: sprintf('No seat pool configured for slot "%s".', $appSlot),
                    context: ['slot_key' => $appSlot],
                );
            }

            $existingByKey = $this->allocations->findByIdempotencyKey($accountId, $idempotencyKey);
            if ($existingByKey !== null) {
                if ($existingByKey['slot_key'] !== $appSlot || $existingByKey['user_id'] !== $toUserId) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entitlements.idempotency_key_conflict',
                        detail: 'Idempotency key was already used for a different transfer.',
                    );
                }

                return [
                    'allocation' => $existingByKey,
                    'released_allocation' => $existingByKey,
                    'pool' => $poolRecord,
                    'reissued_allocations' => $this->allocations->findLiveForPoolOrderedForUpdate($poolRecord['id']),
                    'transferred_ordinal' => $existingByKey['seat_ordinal'],
                    'lease_ttl_seconds' => $this->leaseTtlSeconds,
                    'idempotent_replay' => true,
                ];
            }

            $pool = AccountSeatPool::fromRecord($poolRecord);
            if (!$pool->allowsTransfer()) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.pool_not_active_for_transfer',
                    detail: sprintf('Seat pool "%s" in state "%s" does not permit transfers.', $appSlot, $pool->poolState),
                    context: ['slot_key' => $appSlot, 'pool_state' => $pool->poolState],
                );
            }

            if ($pool->requiresBaseSeat()) {
                $basePoolRecord = $locked[self::BASE_SLOT_KEY] ?? null;
                $toBaseAlloc = $basePoolRecord !== null
                    ? $this->allocations->findLiveByPoolAndUser($basePoolRecord['id'], $toUserId)
                    : null;

                if (
                    $toBaseAlloc === null
                    || !in_array($toBaseAlloc['state'], [SeatAllocation::STATE_ACTIVE, SeatAllocation::STATE_RESERVED_LEASE], true)
                ) {
                    throw new DomainProblem(
                        category: ProblemCategory::Conflict,
                        errorCode: 'entitlements.base_seat_required_first',
                        detail: sprintf('Target user requires an active plan:base seat before transferring "%s".', $appSlot),
                        context: ['slot_key' => $appSlot],
                    );
                }
            }

            $fromAlloc = $this->allocations->findLiveByPoolAndUser($pool->id, $fromUserId);
            if ($fromAlloc === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_allocation_not_found',
                    detail: sprintf('Source user does not hold an active seat in slot "%s".', $appSlot),
                    context: ['slot_key' => $appSlot],
                );
            }

            if (
                $pool->poolState === AccountSeatPool::STATE_OVER_QUOTA_ENFORCED
                && $fromAlloc['state'] === SeatAllocation::STATE_READ_ONLY_EXCESS
            ) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.excess_seat_not_transferable',
                    detail: 'Only active seats may be transferred while pool is in over_quota_enforced state.',
                    context: ['slot_key' => $appSlot],
                );
            }

            $toExisting = $this->allocations->findLiveByPoolAndUser($pool->id, $toUserId);
            if ($toExisting !== null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.seat_already_assigned',
                    detail: sprintf('Target user already holds a seat in slot "%s".', $appSlot),
                    context: ['slot_key' => $appSlot],
                );
            }

            $now = $this->nowUtc();
            $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
            $leaseExpiresIso = $now->modify(sprintf('+%d seconds', $this->leaseTtlSeconds))->format('Y-m-d\TH:i:s.u\Z');

            $preservedOrdinal = $fromAlloc['seat_ordinal'];
            $released = $this->allocations->markReleased($fromAlloc['id'], 'transferred_to_peer', $nowIso);
            if ($released === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.seat_allocation_not_found',
                    detail: 'Source seat allocation could not be transitioned to released.',
                );
            }

            $newEpoch = $pool->poolEpoch + 1;
            $newAllocationId = UuidV7::generate();
            $secretKey = ($this->secretKeyProvider)();
            $custodyProof = $this->signer->signCustodyProof(
                accountId: $accountId,
                slotKey: $appSlot,
                userId: $toUserId,
                assignmentId: $newAllocationId,
                poolEpoch: $newEpoch,
                secretKey: $secretKey,
            );

            // assigned_seats remains strictly unchanged (e.g. 10/10 -> 10/10, 0ms window of 9/10).
            $updatedPool = $this->pools->savePoolState(
                poolId: $pool->id,
                purchasedSeats: $pool->purchasedSeats,
                assignedSeats: $pool->assignedSeats,
                graceExcessSeats: $pool->graceExcessSeats,
                poolState: $pool->poolState,
                graceStartedAt: $pool->graceStartedAt,
                graceEndsAt: $pool->graceEndsAt,
                poolEpoch: $newEpoch,
            );

            $insertResult = $this->allocations->insertReservedLeaseIdempotent([
                'id' => $newAllocationId,
                'pool_id' => $pool->id,
                'account_id' => $accountId,
                'slot_key' => $appSlot,
                'user_id' => $toUserId,
                'seat_ordinal' => $preservedOrdinal,
                'state' => SeatAllocation::STATE_RESERVED_LEASE,
                'is_pinned' => false,
                'pool_epoch' => $newEpoch,
                'custody_proof' => $custodyProof,
                'signing_kid' => $this->signingKid,
                'idempotency_key' => $idempotencyKey,
                'lease_expires_at' => $leaseExpiresIso,
                'assigned_by' => $actorId,
                'released_at' => null,
                'release_reason' => null,
                'created_at' => $nowIso,
                'updated_at' => $nowIso,
            ]);

            $reissued = $this->reissueLiveProofsForPool($pool->id, $newEpoch, $secretKey);

            return [
                'allocation' => $insertResult['record'],
                'released_allocation' => $released,
                'pool' => $updatedPool,
                'reissued_allocations' => $reissued,
                'transferred_ordinal' => $preservedOrdinal,
                'lease_ttl_seconds' => $this->leaseTtlSeconds,
                'idempotent_replay' => !$insertResult['inserted'],
            ];
        });
    }

    /**
     * Releases an app seat with self-healing `grace_excess_seats` ratchet and automatic promotion of the
     * highest-priority `read_only_excess` seat when an `active` seat is freed in `over_quota_enforced`.
     *
     * @return array{
     *     released_allocation: SeatAllocationRecord,
     *     promoted_allocations: list<SeatAllocationRecord>,
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>
     * }
     */
    #[\NoDiscard]
    public function releaseAppSeat(
        string $accountId,
        string $userId,
        string $appSlot,
        string $reason = 'admin_revoked',
    ): array {
        if ($appSlot === self::BASE_SLOT_KEY) {
            return $this->releaseBaseSeat($accountId, $userId, $reason);
        }
        $this->assertValidSlotKey($appSlot);

        return $this->pools->transaction(function () use ($accountId, $userId, $appSlot, $reason): array {
            $locked = $this->pools->lockPoolsCanonical($accountId, [self::BASE_SLOT_KEY, $appSlot]);
            $poolRecord = $locked[$appSlot] ?? null;
            if ($poolRecord === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_pool_not_found',
                    detail: sprintf('No seat pool configured for slot "%s".', $appSlot),
                );
            }

            return $this->releaseSingleLockedPoolSeat(AccountSeatPool::fromRecord($poolRecord), $userId, $reason);
        });
    }

    /**
     * Releases `plan:base` only if `$userId` holds zero live `requires_base_seat` app seats;
     * otherwise fails with `409 entitlements.active_subset_app_seats_attached`.
     *
     * @return array{
     *     released_allocation: SeatAllocationRecord,
     *     promoted_allocations: list<SeatAllocationRecord>,
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>
     * }
     */
    #[\NoDiscard]
    public function releaseBaseSeat(
        string $accountId,
        string $userId,
        string $reason = 'admin_revoked',
    ): array {
        return $this->pools->transaction(function () use ($accountId, $userId, $reason): array {
            $locked = $this->pools->lockAllPoolsForAccountCanonical($accountId);
            $basePoolRecord = $locked[self::BASE_SLOT_KEY] ?? null;
            if ($basePoolRecord === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_pool_not_found',
                    detail: 'No plan:base seat pool configured for account.',
                );
            }

            $attachedDependentSlots = [];
            foreach ($locked as $slotKey => $poolRecord) {
                if ($slotKey === self::BASE_SLOT_KEY || $poolRecord['seat_dependency'] !== 'requires_base_seat') {
                    continue;
                }
                if ($this->allocations->findLiveByPoolAndUser($poolRecord['id'], $userId) !== null) {
                    $attachedDependentSlots[] = $slotKey;
                }
            }

            if ($attachedDependentSlots !== []) {
                sort($attachedDependentSlots, SORT_STRING);

                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.active_subset_app_seats_attached',
                    detail: sprintf(
                        'Cannot release plan:base seat while user holds active dependent app seat(s): %s.',
                        implode(', ', $attachedDependentSlots),
                    ),
                    context: ['dependent_slots' => $attachedDependentSlots],
                );
            }

            return $this->releaseSingleLockedPoolSeat(AccountSeatPool::fromRecord($basePoolRecord), $userId, $reason);
        });
    }

    /**
     * Atomically releases all `app:*` seats first and `plan:base` last in a single serialized
     * transaction (`org.user.deactivated`).
     *
     * @return array{
     *     released_allocations: list<SeatAllocationRecord>,
     *     promoted_allocations: list<SeatAllocationRecord>,
     *     updated_pools: array<string, AccountSeatPoolRecord>,
     *     reissued_by_slot: array<string, list<SeatAllocationRecord>>
     * }
     */
    #[\NoDiscard]
    public function releaseAllUserSeats(
        string $accountId,
        string $userId,
        string $reason = 'user_deactivated',
    ): array {
        return $this->pools->transaction(function () use ($accountId, $userId, $reason): array {
            $locked = $this->pools->lockAllPoolsForAccountCanonical($accountId);

            // Release all non-base seats first, then plan:base last.
            $releaseOrder = [];
            foreach ($locked as $slotKey => $poolRecord) {
                if ($slotKey !== self::BASE_SLOT_KEY) {
                    $releaseOrder[] = $poolRecord;
                }
            }
            if (isset($locked[self::BASE_SLOT_KEY])) {
                $releaseOrder[] = $locked[self::BASE_SLOT_KEY];
            }

            $releasedAllocations = [];
            $promotedAllocations = [];
            $updatedPools = [];
            $reissuedBySlot = [];

            foreach ($releaseOrder as $poolRecord) {
                $live = $this->allocations->findLiveByPoolAndUser($poolRecord['id'], $userId);
                if ($live === null) {
                    continue;
                }

                $outcome = $this->releaseSingleLockedPoolSeat(AccountSeatPool::fromRecord($poolRecord), $userId, $reason);
                $releasedAllocations[] = $outcome['released_allocation'];
                foreach ($outcome['promoted_allocations'] as $promoted) {
                    $promotedAllocations[] = $promoted;
                }
                $updatedPools[$poolRecord['slot_key']] = $outcome['pool'];
                $reissuedBySlot[$poolRecord['slot_key']] = $outcome['reissued_allocations'];
            }

            return [
                'released_allocations' => $releasedAllocations,
                'promoted_allocations' => $promotedAllocations,
                'updated_pools' => $updatedPools,
                'reissued_by_slot' => $reissuedBySlot,
            ];
        });
    }

    /**
     * Handles organization user lifecycle events:
     * - `org.user.suspended`: preserves ALL seats (vacation/sick leave; caller increments `rev_epoch`).
     * - `org.user.deactivated`: calls `releaseAllUserSeats()` atomically.
     *
     * @return array{
     *     event_type: string,
     *     seats_preserved: bool,
     *     released_count: int,
     *     released_allocations: list<SeatAllocationRecord>,
     *     updated_pools: array<string, AccountSeatPoolRecord>
     * }
     */
    #[\NoDiscard]
    public function handleUserLifecycleEvent(string $accountId, string $userId, string $eventType): array
    {
        if ($eventType === 'org.user.suspended') {
            return [
                'event_type' => $eventType,
                'seats_preserved' => true,
                'released_count' => 0,
                'released_allocations' => [],
                'updated_pools' => [],
            ];
        }

        if ($eventType === 'org.user.deactivated') {
            $result = $this->releaseAllUserSeats($accountId, $userId, 'user_deactivated');

            return [
                'event_type' => $eventType,
                'seats_preserved' => false,
                'released_count' => count($result['released_allocations']),
                'released_allocations' => $result['released_allocations'],
                'updated_pools' => $result['updated_pools'],
            ];
        }

        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entitlements.unsupported_lifecycle_event',
            detail: sprintf('Unsupported user lifecycle event "%s".', $eventType),
        );
    }

    /**
     * Confirms a `reserved_lease` allocation after Tenant Plane `Tx1` commits (`Tx0-post`, `S04`/`S05`).
     *
     * @return SeatAllocationRecord
     */
    #[\NoDiscard]
    public function confirmSeatLease(string $accountId, string $allocationId): array
    {
        return $this->pools->transaction(function () use ($accountId, $allocationId): array {
            $existing = $this->allocations->findById($accountId, $allocationId);
            if ($existing === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_allocation_not_found',
                    detail: 'Seat allocation not found for lease confirmation.',
                );
            }

            if ($existing['state'] === SeatAllocation::STATE_ACTIVE || $existing['state'] === SeatAllocation::STATE_READ_ONLY_EXCESS) {
                return $existing;
            }

            if ($existing['state'] === SeatAllocation::STATE_RELEASED) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.seat_lease_expired',
                    detail: 'Seat lease has already been released or expired.',
                    context: ['release_reason' => $existing['release_reason']],
                );
            }

            $confirmed = $this->allocations->confirmLease($accountId, $allocationId);
            if ($confirmed === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'entitlements.seat_lease_expired',
                    detail: 'Seat lease could not be confirmed.',
                );
            }

            return $confirmed;
        });
    }

    /**
     * Sweeps expired `reserved_lease` allocations (`lease_expires_at <= now`), decrementing `assigned_seats`,
     * bumping `pool_epoch`, and re-signing remaining live seats.
     *
     * @return array{
     *     swept_count: int,
     *     swept_allocation_ids: list<string>,
     *     updated_pools: array<string, AccountSeatPoolRecord>
     * }
     */
    #[\NoDiscard]
    public function sweepExpiredLeases(?DateTimeImmutable $asOf = null, int $limit = 200): array
    {
        $now = ($asOf ?? $this->nowUtc())->setTimezone(new DateTimeZone('UTC'));
        $nowIso = $now->format('Y-m-d\TH:i:s.u\Z');
        $candidates = $this->allocations->findExpiredReservedLeases($nowIso, $limit);

        $sweptIds = [];
        $updatedPools = [];

        foreach ($candidates as $candidate) {
            $outcome = $this->pools->transaction(function () use ($candidate, $now, $nowIso): ?array {
                $locked = $this->pools->lockPoolsCanonical($candidate['account_id'], [$candidate['slot_key']]);
                $poolRecord = $locked[$candidate['slot_key']] ?? null;
                if ($poolRecord === null) {
                    return null;
                }

                $fresh = $this->allocations->findById($candidate['account_id'], $candidate['id']);
                if (
                    $fresh === null
                    || $fresh['state'] !== SeatAllocation::STATE_RESERVED_LEASE
                    || $fresh['lease_expires_at'] === null
                    || new DateTimeImmutable($fresh['lease_expires_at']) > $now
                ) {
                    return null;
                }

                $released = $this->allocations->markReleased($fresh['id'], 'lease_expired', $nowIso);
                if ($released === null) {
                    return null;
                }

                $pool = AccountSeatPool::fromRecord($poolRecord);
                $newAssigned = max(0, $pool->assignedSeats - 1);
                $newGraceExcess = max(0, $newAssigned - $pool->purchasedSeats);
                $newState = $pool->poolState;
                $newGraceStarted = $pool->graceStartedAt;
                $newGraceEnds = $pool->graceEndsAt;
                if (
                    in_array($pool->poolState, [AccountSeatPool::STATE_GRACE_OVER_QUOTA, AccountSeatPool::STATE_OVER_QUOTA_ENFORCED], true)
                    && $newAssigned <= $pool->purchasedSeats
                ) {
                    $newState = AccountSeatPool::STATE_ACTIVE;
                    $newGraceExcess = 0;
                    $newGraceStarted = null;
                    $newGraceEnds = null;
                }
                $newEpoch = $pool->poolEpoch + 1;

                $savedPool = $this->pools->savePoolState(
                    poolId: $pool->id,
                    purchasedSeats: $pool->purchasedSeats,
                    assignedSeats: $newAssigned,
                    graceExcessSeats: $newGraceExcess,
                    poolState: $newState,
                    graceStartedAt: $newGraceStarted,
                    graceEndsAt: $newGraceEnds,
                    poolEpoch: $newEpoch,
                );

                $secretKey = ($this->secretKeyProvider)();
                $this->reissueLiveProofsForPool($pool->id, $newEpoch, $secretKey);

                return [
                    'allocation_id' => $fresh['id'],
                    'pool' => $savedPool,
                ];
            });

            if ($outcome !== null) {
                $sweptIds[] = $outcome['allocation_id'];
                $updatedPools[$outcome['pool']['account_id'].':'.$outcome['pool']['slot_key']] = $outcome['pool'];
            }
        }

        return [
            'swept_count' => count($sweptIds),
            'swept_allocation_ids' => $sweptIds,
            'updated_pools' => $updatedPools,
        ];
    }

    /**
     * Marks or unmarks a seat allocation as pinned (`is_pinned`) for Day 14 downgrade survival priority.
     *
     * @return SeatAllocationRecord
     */
    #[\NoDiscard]
    public function pinSeat(string $accountId, string $allocationId, bool $isPinned): array
    {
        $updated = $this->allocations->setPinned($accountId, $allocationId, $isPinned);
        if ($updated === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'entitlements.seat_allocation_not_found',
                detail: 'Seat allocation not found for pin update.',
            );
        }

        return $updated;
    }

    /**
     * @return array{
     *     released_allocation: SeatAllocationRecord,
     *     promoted_allocations: list<SeatAllocationRecord>,
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>
     * }
     */
    private function releaseSingleLockedPoolSeat(AccountSeatPool $pool, string $userId, string $reason): array
    {
        $live = $this->allocations->findLiveByPoolAndUser($pool->id, $userId);
        if ($live === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'entitlements.seat_allocation_not_found',
                detail: sprintf('User does not hold a live seat in slot "%s".', $pool->slotKey),
                context: ['slot_key' => $pool->slotKey],
            );
        }

        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');
        $released = $this->allocations->markReleased($live['id'], $reason, $nowIso);
        if ($released === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'entitlements.seat_allocation_not_found',
                detail: 'Seat allocation was already released.',
            );
        }

        $newAssigned = max(0, $pool->assignedSeats - 1);
        $newGraceExcess = max(0, $newAssigned - $pool->purchasedSeats);
        $newState = $pool->poolState;
        $newGraceStarted = $pool->graceStartedAt;
        $newGraceEnds = $pool->graceEndsAt;

        if (
            in_array($pool->poolState, [AccountSeatPool::STATE_GRACE_OVER_QUOTA, AccountSeatPool::STATE_OVER_QUOTA_ENFORCED], true)
            && $newAssigned <= $pool->purchasedSeats
        ) {
            $newState = AccountSeatPool::STATE_ACTIVE;
            $newGraceExcess = 0;
            $newGraceStarted = null;
            $newGraceEnds = null;
        }

        $newEpoch = $pool->poolEpoch + 1;
        $updatedPool = $this->pools->savePoolState(
            poolId: $pool->id,
            purchasedSeats: $pool->purchasedSeats,
            assignedSeats: $newAssigned,
            graceExcessSeats: $newGraceExcess,
            poolState: $newState,
            graceStartedAt: $newGraceStarted,
            graceEndsAt: $newGraceEnds,
            poolEpoch: $newEpoch,
        );

        $secretKey = ($this->secretKeyProvider)();
        $remaining = $this->allocations->findLiveForPoolOrderedForUpdate($pool->id);
        $activeCount = 0;
        foreach ($remaining as $item) {
            if ($item['state'] === SeatAllocation::STATE_ACTIVE || $item['state'] === SeatAllocation::STATE_RESERVED_LEASE) {
                ++$activeCount;
            }
        }

        $promoted = [];
        $reissued = [];
        foreach ($remaining as $item) {
            $targetState = $item['state'];
            if ($item['state'] === SeatAllocation::STATE_READ_ONLY_EXCESS) {
                if ($newState === AccountSeatPool::STATE_ACTIVE || $activeCount < $pool->purchasedSeats) {
                    $targetState = SeatAllocation::STATE_ACTIVE;
                    ++$activeCount;
                }
            }

            $proof = $this->signer->signCustodyProof(
                accountId: $item['account_id'],
                slotKey: $item['slot_key'],
                userId: $item['user_id'],
                assignmentId: $item['id'],
                poolEpoch: $newEpoch,
                secretKey: $secretKey,
            );

            $updatedAlloc = $this->allocations->updateStateAndProof(
                allocationId: $item['id'],
                state: $targetState,
                poolEpoch: $newEpoch,
                custodyProof: $proof,
                signingKid: $this->signingKid,
            );
            $reissued[] = $updatedAlloc;
            if ($item['state'] === SeatAllocation::STATE_READ_ONLY_EXCESS && $targetState === SeatAllocation::STATE_ACTIVE) {
                $promoted[] = $updatedAlloc;
            }
        }

        return [
            'released_allocation' => $released,
            'promoted_allocations' => $promoted,
            'pool' => $updatedPool,
            'reissued_allocations' => $reissued,
        ];
    }

    /**
     * Re-signs all live allocations in `$poolId` for `$newPoolEpoch` (ADR-N39 anti-replay invariant).
     *
     * @return list<SeatAllocationRecord>
     */
    private function reissueLiveProofsForPool(string $poolId, int $newPoolEpoch, string $secretKey): array
    {
        $live = $this->allocations->findLiveForPoolOrderedForUpdate($poolId);
        $reissued = [];

        foreach ($live as $row) {
            if ($row['pool_epoch'] === $newPoolEpoch) {
                $reissued[] = $row;
                continue;
            }

            $proof = $this->signer->signCustodyProof(
                accountId: $row['account_id'],
                slotKey: $row['slot_key'],
                userId: $row['user_id'],
                assignmentId: $row['id'],
                poolEpoch: $newPoolEpoch,
                secretKey: $secretKey,
            );

            $reissued[] = $this->allocations->updateStateAndProof(
                allocationId: $row['id'],
                state: $row['state'],
                poolEpoch: $newPoolEpoch,
                custodyProof: $proof,
                signingKid: $this->signingKid,
            );
        }

        return $reissued;
    }

    /**
     * @param list<int> $occupied
     */
    private function nextFreeOrdinal(array $occupied): int
    {
        $set = array_fill_keys($occupied, true);
        $candidate = 1;
        while (isset($set[$candidate])) {
            ++$candidate;
        }

        return $candidate;
    }

    private function assertValidSlotKey(string $slotKey): void
    {
        if (preg_match(AccountSeatPool::SLOT_PATTERN, $slotKey) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_slot_key',
                detail: sprintf('Invalid seat slot_key "%s".', $slotKey),
            );
        }
    }

    private function assertValidIdempotencyKey(string $idempotencyKey): void
    {
        $len = strlen($idempotencyKey);
        if ($len < 1 || $len > 160) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_idempotency_key',
                detail: 'idempotency_key must be between 1 and 160 bytes.',
            );
        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
