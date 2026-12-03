<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;

/**
 * Tenant-Plane seat custody coordinator strictly enforcing `S04` (`Tx0` -> `Tx1` -> `Tx0-post`)
 * and `S05` (persist durable outbox intent before remote effects, reconcile by `operation_id`).
 *
 * Execution phases:
 * 1. `Tx0` (`DB::transactionLevel() === 0`): pre-flight checks + Wire call to Control Plane (`assign` / `transfer` / `release`).
 * 2. `Tx1` (local `acc_<hex>` DB transaction ONLY): mutate `access.acc_seat_pool_caps`,
 *    `access.acc_app_seat_assignments`, `access.acc_active_role_sessions` (SingleActiveRole fallback),
 *    `access.acc_subject_epochs.app_seat_epoch`, and write durable intent to `access.acc_seat_mutation_outbox`.
 *    STRICTLY ZERO Redis I/O and ZERO Wire I/O inside `Tx1`!
 * 3. `Tx0-post` (strictly AFTER `Tx1` `COMMIT`, `transactionLevel() === 0`): warm Redis cache
 *    and invoke Wire `confirmSeatLease` by `operation_id`, marking outbox dispatched on success.
 *
 * @phpstan-import-type AppSeatAssignmentRecord from AppSeatProjectionRepository
 * @phpstan-import-type SeatPoolCapRecord from AppSeatProjectionRepository
 */
final readonly class TenantSeatCustodyCoordinator
{
    /**
     * @param ?Closure(array<string, mixed>): array<string, mixed> $wireAssignSeat `Tx0` Wire caller for assign
     * @param ?Closure(array<string, mixed>): array<string, mixed> $wireTransferSeat `Tx0` Wire caller for transfer
     * @param ?Closure(array<string, mixed>): array<string, mixed> $wireReleaseSeat `Tx0` Wire caller for release
     * @param ?Closure(string, string, string): array<string, mixed> $wireConfirmLease `Tx0-post` Wire caller `(accountId, cpAllocationId, operationId)`
     * @param ?Closure(string, string, int, list<AppSeatAssignmentRecord>, list<string>): void $redisWarmup `Tx0-post` Redis warm-up `(accountId, slotKey, poolEpoch, liveAssignments, affectedUserIds)`
     * @param ?Closure(): DateTimeImmutable $clock Optional deterministic UTC clock
     */
    public function __construct(
        private AppSeatProjectionRepository $projections,
        private ?EpochFenceRepository $epochFence = null,
        private ?ActiveRoleSessionRepository $roleSessions = null,
        private ?RoleRepository $roles = null,
        private ?Closure $wireAssignSeat = null,
        private ?Closure $wireTransferSeat = null,
        private ?Closure $wireReleaseSeat = null,
        private ?Closure $wireConfirmLease = null,
        private ?Closure $redisWarmup = null,
        private ?Closure $clock = null,
    ) {}

    /**
     * Full non-2PC `assignAppSeat` flow (`Tx0` -> `Tx1` -> `Tx0-post`).
     *
     * @return array{
     *     operation_id: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     pool_epoch: int,
     *     lease_confirmed: bool
     * }
     */
    #[\NoDiscard]
    public function assignAppSeat(
        string $accountId,
        string $userId,
        string $appSlot,
        string $actorId,
        ?string $idempotencyKey = null,
        ?string $operationId = null,
        int $policyEpoch = 1,
        int $snapshotRevision = 1,
    ): array {
        $this->assertOutsideTransaction('assignAppSeat:Tx0');
        if ($this->wireAssignSeat === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.seat_wire_client_unconfigured',
                detail: 'Control Plane assignAppSeat Wire callback is not configured.',
            );
        }

        $opId = $operationId ?? UuidV7::generate();
        $idemp = $idempotencyKey ?? 'assign:'.$opId;

        // Tx0: Remote Control Plane serialized seat reservation (30s reserved_lease).
        $grant = ($this->wireAssignSeat)([
            'account_id' => $accountId,
            'user_id' => $userId,
            'slot_key' => $appSlot,
            'actor_id' => $actorId,
            'idempotency_key' => $idemp,
            'operation_id' => $opId,
        ]);

        return $this->commitGrantAndRunPostCommit(
            grant: $grant,
            accountId: $accountId,
            slotKey: $appSlot,
            actorId: $actorId,
            operationId: $opId,
            eventType: 'seat.custody.confirmed',
            revokedUserId: null,
            policyEpoch: $policyEpoch,
            snapshotRevision: $snapshotRevision,
        );
    }

    /**
     * Full non-2PC atomic `transferAppSeat` flow at `10/10` (`Tx0` -> `Tx1` -> `Tx0-post`).
     *
     * @return array{
     *     operation_id: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     pool_epoch: int,
     *     lease_confirmed: bool
     * }
     */
    #[\NoDiscard]
    public function transferAppSeat(
        string $accountId,
        string $fromUserId,
        string $toUserId,
        string $appSlot,
        string $actorId,
        ?string $idempotencyKey = null,
        ?string $operationId = null,
        int $policyEpoch = 1,
        int $snapshotRevision = 1,
    ): array {
        $this->assertOutsideTransaction('transferAppSeat:Tx0');
        if ($this->wireTransferSeat === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.seat_wire_client_unconfigured',
                detail: 'Control Plane transferAppSeat Wire callback is not configured.',
            );
        }

        $opId = $operationId ?? UuidV7::generate();
        $idemp = $idempotencyKey ?? 'transfer:'.$opId;

        // Tx0: Remote Control Plane atomic 10/10 transfer (0 ms window of 9/10).
        $grant = ($this->wireTransferSeat)([
            'account_id' => $accountId,
            'from_user_id' => $fromUserId,
            'to_user_id' => $toUserId,
            'slot_key' => $appSlot,
            'actor_id' => $actorId,
            'idempotency_key' => $idemp,
            'operation_id' => $opId,
        ]);

        return $this->commitGrantAndRunPostCommit(
            grant: $grant,
            accountId: $accountId,
            slotKey: $appSlot,
            actorId: $actorId,
            operationId: $opId,
            eventType: 'seat.custody.transferred',
            revokedUserId: $fromUserId,
            policyEpoch: $policyEpoch,
            snapshotRevision: $snapshotRevision,
        );
    }

    /**
     * Full non-2PC `releaseAppSeat` flow (`Tx0` -> `Tx1` -> `Tx0-post`).
     *
     * @return array{
     *     operation_id: string,
     *     slot_key: string,
     *     released_user_id: string,
     *     pool_epoch: int
     * }
     */
    #[\NoDiscard]
    public function releaseAppSeat(
        string $accountId,
        string $userId,
        string $appSlot,
        string $reason = 'admin_revoked',
        ?string $operationId = null,
        int $policyEpoch = 1,
        int $snapshotRevision = 1,
    ): array {
        $this->assertOutsideTransaction('releaseAppSeat:Tx0');
        if ($this->wireReleaseSeat === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.seat_wire_client_unconfigured',
                detail: 'Control Plane releaseAppSeat Wire callback is not configured.',
            );
        }

        $opId = $operationId ?? UuidV7::generate();

        // Tx0: Remote Control Plane release + ratchet + proof re-issue.
        $result = ($this->wireReleaseSeat)([
            'account_id' => $accountId,
            'user_id' => $userId,
            'slot_key' => $appSlot,
            'reason' => $reason,
            'operation_id' => $opId,
        ]);

        /** @var array<string, mixed> $pool */
        $pool = $result['pool'];
        /** @var array<string, mixed> $released */
        $released = $result['released_allocation'];
        /** @var list<array<string, mixed>> $reissued */
        $reissued = is_array($result['reissued_allocations'] ?? null) ? $result['reissued_allocations'] : [];

        $poolEpoch = (int) $pool['pool_epoch'];
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        // Tx1: Strictly local DB mutations + durable outbox intent (ZERO Redis/Wire I/O).
        $liveProjected = $this->projections->transaction(function () use (
            $accountId,
            $userId,
            $appSlot,
            $pool,
            $released,
            $reissued,
            $poolEpoch,
            $opId,
            $nowIso,
            $policyEpoch,
            $snapshotRevision,
        ): array {
            $this->projections->upsertPoolCap($this->buildPoolCapRecord($pool, $policyEpoch, $snapshotRevision, $nowIso));
            $this->projections->revokeAssignment($accountId, $userId, $appSlot, $nowIso);
            $this->projectReissuedAllocations($accountId, $reissued, $nowIso);

            $this->switchAffectedRoleSessions($accountId, $userId, $appSlot);

            $affectedUsers = [$userId];
            foreach ($reissued as $row) {
                $affectedUsers[] = (string) $row['user_id'];
            }
            foreach (array_values(array_unique($affectedUsers)) as $uid) {
                $this->epochFence?->bumpAppSeatEpoch($accountId, $uid);
            }

            $this->projections->recordOutboxIntent([
                'account_id' => $accountId,
                'id' => UuidV7::generate(),
                'operation_id' => $opId,
                'event_type' => 'seat.custody.released',
                'cp_allocation_id' => (string) $released['id'],
                'slot_key' => $appSlot,
                'pool_epoch' => $poolEpoch,
                'payload' => [
                    'account_id' => $accountId,
                    'slot_key' => $appSlot,
                    'released_user_id' => $userId,
                    'cp_allocation_id' => (string) $released['id'],
                    'pool_epoch' => $poolEpoch,
                ],
                'created_at' => $nowIso,
                'dispatched_at' => null,
            ]);

            return $this->projections->findLiveAssignmentsForSlot($accountId, $appSlot);
        });

        // Tx0-post: Strictly after COMMIT, warm Redis cache.
        $this->assertOutsideTransaction('releaseAppSeat:Tx0-post');
        if ($this->redisWarmup !== null) {
            ($this->redisWarmup)($accountId, $appSlot, $poolEpoch, $liveProjected, [$userId]);
        }
        $this->projections->markOutboxDispatched($accountId, $opId, $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z'));

        return [
            'operation_id' => $opId,
            'slot_key' => $appSlot,
            'released_user_id' => $userId,
            'pool_epoch' => $poolEpoch,
        ];
    }

    /**
     * Projects a Control Plane Day 14 downgrade / pool state sync into Tenant Plane (`Tx1` -> `Tx0-post`).
     *
     * @param array<string, mixed> $pool
     * @param list<array<string, mixed>> $reissuedAllocations
     */
    public function projectPoolTransition(
        string $accountId,
        array $pool,
        array $reissuedAllocations,
        int $policyEpoch = 1,
        int $snapshotRevision = 1,
    ): void {
        $this->assertOutsideTransaction('projectPoolTransition:Tx0');
        $slotKey = (string) $pool['slot_key'];
        $poolEpoch = (int) $pool['pool_epoch'];
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        // Tx1: Strictly local tenant DB projection.
        [$liveProjected, $affectedUsers] = $this->projections->transaction(function () use (
            $accountId,
            $slotKey,
            $pool,
            $reissuedAllocations,
            $nowIso,
            $policyEpoch,
            $snapshotRevision,
        ): array {
            $this->projections->upsertPoolCap($this->buildPoolCapRecord($pool, $policyEpoch, $snapshotRevision, $nowIso));
            $this->projectReissuedAllocations($accountId, $reissuedAllocations, $nowIso);

            $users = [];
            foreach ($reissuedAllocations as $row) {
                $uid = (string) $row['user_id'];
                $users[] = $uid;
                $this->epochFence?->bumpAppSeatEpoch($accountId, $uid);
            }

            return [
                $this->projections->findLiveAssignmentsForSlot($accountId, $slotKey),
                array_values(array_unique($users)),
            ];
        });

        // Tx0-post: Strictly after COMMIT, warm Redis cache.
        $this->assertOutsideTransaction('projectPoolTransition:Tx0-post');
        if ($this->redisWarmup !== null) {
            ($this->redisWarmup)($accountId, $slotKey, $poolEpoch, $liveProjected, $affectedUsers);
        }
    }

    /**
     * @param array<string, mixed> $grant
     * @return array{
     *     operation_id: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     seat_ordinal: int,
     *     pool_epoch: int,
     *     lease_confirmed: bool
     * }
     */
    private function commitGrantAndRunPostCommit(
        array $grant,
        string $accountId,
        string $slotKey,
        string $actorId,
        string $operationId,
        string $eventType,
        ?string $revokedUserId,
        int $policyEpoch,
        int $snapshotRevision,
    ): array {
        /** @var array<string, mixed> $allocation */
        $allocation = $grant['allocation'];
        /** @var array<string, mixed> $pool */
        $pool = $grant['pool'];
        /** @var list<array<string, mixed>> $reissued */
        $reissued = is_array($grant['reissued_allocations'] ?? null) ? $grant['reissued_allocations'] : [$allocation];

        $cpAllocationId = (string) $allocation['id'];
        $targetUserId = (string) $allocation['user_id'];
        $seatOrdinal = (int) $allocation['seat_ordinal'];
        $poolEpoch = (int) $pool['pool_epoch'];
        $nowIso = $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z');

        // Tx1: Strictly local DB mutations (acc_seat_pool_caps + acc_app_seat_assignments + outbox intent).
        // ZERO Redis I/O and ZERO Wire I/O inside Tx1 (S04)!
        [$liveProjected, $affectedUsers] = $this->projections->transaction(function () use (
            $accountId,
            $slotKey,
            $actorId,
            $operationId,
            $eventType,
            $revokedUserId,
            $allocation,
            $pool,
            $reissued,
            $cpAllocationId,
            $targetUserId,
            $poolEpoch,
            $nowIso,
            $policyEpoch,
            $snapshotRevision,
        ): array {
            $this->projections->upsertPoolCap($this->buildPoolCapRecord($pool, $policyEpoch, $snapshotRevision, $nowIso));

            if ($revokedUserId !== null) {
                $this->projections->revokeAssignment($accountId, $revokedUserId, $slotKey, $nowIso);
                $this->switchAffectedRoleSessions($accountId, $revokedUserId, $slotKey);
            }

            $this->projections->upsertAssignment($this->mapCpAllocationToTenantRecord($allocation, $nowIso));
            $this->projectReissuedAllocations($accountId, $reissued, $nowIso);

            $users = [$targetUserId];
            if ($revokedUserId !== null) {
                $users[] = $revokedUserId;
            }
            foreach ($reissued as $row) {
                $users[] = (string) $row['user_id'];
            }
            $uniqueUsers = array_values(array_unique($users));
            foreach ($uniqueUsers as $uid) {
                $this->epochFence?->bumpAppSeatEpoch($accountId, $uid);
            }

            $this->projections->recordOutboxIntent([
                'account_id' => $accountId,
                'id' => UuidV7::generate(),
                'operation_id' => $operationId,
                'event_type' => $eventType,
                'cp_allocation_id' => $cpAllocationId,
                'slot_key' => $slotKey,
                'pool_epoch' => $poolEpoch,
                'payload' => [
                    'operation_id' => $operationId,
                    'account_id' => $accountId,
                    'event_type' => $eventType,
                    'cp_allocation_id' => $cpAllocationId,
                    'slot_key' => $slotKey,
                    'user_id' => $targetUserId,
                    'actor_id' => $actorId,
                    'revoked_user_id' => $revokedUserId,
                    'pool_epoch' => $poolEpoch,
                ],
                'created_at' => $nowIso,
                'dispatched_at' => null,
            ]);

            return [
                $this->projections->findLiveAssignmentsForSlot($accountId, $slotKey),
                $uniqueUsers,
            ];
        });

        // Tx0-post: STRICTLY AFTER Tx1 COMMIT (S04)!
        $this->assertOutsideTransaction('commitGrantAndRunPostCommit:Tx0-post');

        if ($this->redisWarmup !== null) {
            ($this->redisWarmup)($accountId, $slotKey, $poolEpoch, $liveProjected, $affectedUsers);
        }

        $leaseConfirmed = false;
        if ($this->wireConfirmLease !== null) {
            try {
                ($this->wireConfirmLease)($accountId, $cpAllocationId, $operationId);
                $leaseConfirmed = true;
                $this->projections->markOutboxDispatched($accountId, $operationId, $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z'));
            } catch (\Throwable) {
                // S05/S06: leave durable outbox intent pending for SeatCustodyReconcilerService by operation_id.
                $leaseConfirmed = false;
            }
        }

        return [
            'operation_id' => $operationId,
            'cp_allocation_id' => $cpAllocationId,
            'slot_key' => $slotKey,
            'user_id' => $targetUserId,
            'seat_ordinal' => $seatOrdinal,
            'pool_epoch' => $poolEpoch,
            'lease_confirmed' => $leaseConfirmed,
        ];
    }

    /**
     * @param list<array<string, mixed>> $reissued
     */
    private function projectReissuedAllocations(string $accountId, array $reissued, string $nowIso): void
    {
        foreach ($reissued as $row) {
            $status = ($row['state'] ?? 'active') === 'read_only_excess' ? 'read_only_excess' : 'active';
            $this->projections->upsertAssignment([
                'id' => UuidV7::generate(),
                'account_id' => $accountId,
                'cp_allocation_id' => (string) $row['id'],
                'slot_key' => (string) $row['slot_key'],
                'user_id' => (string) $row['user_id'],
                'seat_ordinal' => (int) $row['seat_ordinal'],
                'status' => $status,
                'is_pinned' => (bool) ($row['is_pinned'] ?? false),
                'custody_proof' => (string) $row['custody_proof'],
                'signing_kid' => (string) $row['signing_kid'],
                'pool_epoch' => (int) $row['pool_epoch'],
                'assigned_by' => (string) $row['assigned_by'],
                'assigned_at' => (string) ($row['created_at'] ?? $nowIso),
                'revoked_at' => null,
                'updated_at' => $nowIso,
            ]);
        }
    }

    /**
     * Switches any active role session whose role requires `$revokedSlotKey` to `fallback_role_id` or `NULL`.
     */
    private function switchAffectedRoleSessions(string $accountId, string $userId, string $revokedSlotKey): void
    {
        if ($this->roleSessions === null || $this->roles === null) {
            return;
        }

        $sessions = $this->roleSessions->findActiveForUser($accountId, $userId);
        foreach ($sessions as $session) {
            $activeRoleId = $session['active_role_id'];
            if ($activeRoleId === null) {
                continue;
            }
            $activeRole = $this->roles->findById($accountId, $activeRoleId);
            if ($activeRole === null || $activeRole['required_app_slot'] !== $revokedSlotKey) {
                continue;
            }

            $nextRoleId = null;
            if ($session['fallback_role_id'] !== null) {
                $fallbackRole = $this->roles->findById($accountId, $session['fallback_role_id']);
                if ($fallbackRole !== null && $fallbackRole['required_app_slot'] !== $revokedSlotKey) {
                    $nextRoleId = $fallbackRole['id'];
                }
            }

            $this->roleSessions->upsertSession([
                'account_id' => $session['account_id'],
                'session_id' => $session['session_id'],
                'user_id' => $session['user_id'],
                'active_role_id' => $nextRoleId,
                'fallback_role_id' => $session['fallback_role_id'],
                'active_assignment_id' => $nextRoleId === null ? null : $session['active_assignment_id'],
                'bound_company_id' => $session['bound_company_id'],
                'role_epoch' => $session['role_epoch'] + 1,
                'updated_at' => $this->nowUtc()->format('Y-m-d\TH:i:s.u\Z'),
            ]);
            $this->epochFence?->bumpRoleEpoch($accountId, $userId);
        }
    }

    /**
     * @param array<string, mixed> $pool
     * @return SeatPoolCapRecord
     */
    private function buildPoolCapRecord(array $pool, int $policyEpoch, int $snapshotRevision, string $nowIso): array
    {
        return [
            'account_id' => (string) $pool['account_id'],
            'slot_key' => (string) $pool['slot_key'],
            'edition_code' => (string) ($pool['edition_code'] ?? 'standard'),
            'licensing_mode' => (string) ($pool['licensing_mode'] ?? 'per_seat_subset'),
            'seat_dependency' => (string) ($pool['seat_dependency'] ?? 'requires_base_seat'),
            'purchased_seats' => (int) $pool['purchased_seats'],
            'assigned_seats' => (int) $pool['assigned_seats'],
            'grace_excess_seats' => (int) ($pool['grace_excess_seats'] ?? 0),
            'pool_state' => (string) ($pool['pool_state'] ?? 'active'),
            'grace_ends_at' => isset($pool['grace_ends_at']) ? (string) $pool['grace_ends_at'] : null,
            'pool_epoch' => (int) $pool['pool_epoch'],
            'policy_epoch' => max(1, $policyEpoch),
            'snapshot_revision' => max(1, $snapshotRevision),
            'synced_at' => $nowIso,
        ];
    }

    /**
     * @param array<string, mixed> $allocation
     * @return AppSeatAssignmentRecord
     */
    private function mapCpAllocationToTenantRecord(array $allocation, string $nowIso): array
    {
        $status = ($allocation['state'] ?? 'active') === 'read_only_excess' ? 'read_only_excess' : 'active';

        return [
            'id' => UuidV7::generate(),
            'account_id' => (string) $allocation['account_id'],
            'cp_allocation_id' => (string) $allocation['id'],
            'slot_key' => (string) $allocation['slot_key'],
            'user_id' => (string) $allocation['user_id'],
            'seat_ordinal' => (int) $allocation['seat_ordinal'],
            'status' => $status,
            'is_pinned' => (bool) ($allocation['is_pinned'] ?? false),
            'custody_proof' => (string) $allocation['custody_proof'],
            'signing_kid' => (string) $allocation['signing_kid'],
            'pool_epoch' => (int) $allocation['pool_epoch'],
            'assigned_by' => (string) $allocation['assigned_by'],
            'assigned_at' => (string) ($allocation['created_at'] ?? $nowIso),
            'revoked_at' => null,
            'updated_at' => $nowIso,
        ];
    }

    private function assertOutsideTransaction(string $phase): void
    {
        if ($this->projections->transactionLevel() !== 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'access.external_io_in_transaction',
                detail: sprintf('S04 violation: phase "%s" must execute outside any DB transaction (level=%d).', $phase, $this->projections->transactionLevel()),
                httpStatusOverride: 500,
            );
        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
