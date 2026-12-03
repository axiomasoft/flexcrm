<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Domain\Entities\SeatAllocation;

/**
 * 14-day over-quota downgrade state machine (`ADR-N23`, `ADR-N39`):
 * - On downgrade (e.g. `10 -> 5`): enters `grace_over_quota` with `grace_excess_seats = 5`, `grace_ends_at = now + 14d`.
 *   All 10 seats continue full read/write during Days `0..13`; 11th assignment is rejected (`409`).
 * - On Day 14 (`now >= grace_ends_at`): sorts live seats deterministically by `is_pinned DESC, seat_ordinal ASC, id ASC`:
 *   - First `purchased_seats` (5) REMAIN `state = 'active'` (full read/write uninterrupted).
 *   - Exactly `actual_assigned - purchased_seats` (5) excess seats transition to `state = 'read_only_excess'`.
 *   - Pool transitions to `pool_state = 'over_quota_enforced'`, `pool_epoch++`, all live proofs re-signed.
 *   - Strictly 0 bytes of customer data deleted; `plan:base` unaffected when downgrading an `app:*` slot.
 * - Owner notifications emitted at Days `[0, 7, 11, 13, 14]` referencing `tariffs_resolve_over_quota_seats`.
 *
 * @phpstan-import-type AccountSeatPoolRecord from SeatPoolRepository
 * @phpstan-import-type SeatAllocationRecord from SeatAllocationRepository
 */
final readonly class OverQuotaGraceTransitionService
{
    public const int GRACE_PERIOD_DAYS = 14;
    public const string RESOLUTION_ACTION = 'tariffs_resolve_over_quota_seats';

    /** @var list<int> */
    public const array NOTIFICATION_DAYS = [0, 7, 11, 13, 14];

    /**
     * @param Closure(): string $secretKeyProvider Returns 64-byte Ed25519 secret key
     * @param ?Closure(): DateTimeImmutable $clock Optional deterministic UTC clock
     * @param ?Closure(array<string, mixed>): void $notificationEmitter Optional owner notification dispatcher
     */
    public function __construct(
        private SeatPoolRepository $pools,
        private SeatAllocationRepository $allocations,
        private Ed25519SnapshotSigner $signer,
        private string $signingKid,
        private Closure $secretKeyProvider,
        private ?Closure $clock = null,
        private ?Closure $notificationEmitter = null,
    ) {}

    /**
     * Applies a seat quantity change (downgrade or upgrade) on `(accountId, slotKey)`.
     *
     * @return array{
     *     pool: AccountSeatPoolRecord,
     *     reissued_allocations: list<SeatAllocationRecord>,
     *     notification: ?array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function applyPurchasedSeatsChange(
        string $accountId,
        string $slotKey,
        int $newPurchasedSeats,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($newPurchasedSeats < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entitlements.invalid_seat_quantity',
                detail: 'purchased_seats must be >= 0.',
            );
        }

        $nowUtc = ($now ?? $this->nowUtc())->setTimezone(new DateTimeZone('UTC'));

        return $this->pools->transaction(function () use ($accountId, $slotKey, $newPurchasedSeats, $nowUtc): array {
            $lockSlots = $slotKey === ControlPlaneSeatAllocator::BASE_SLOT_KEY
                ? [ControlPlaneSeatAllocator::BASE_SLOT_KEY]
                : [ControlPlaneSeatAllocator::BASE_SLOT_KEY, $slotKey];

            $locked = $this->pools->lockPoolsCanonical($accountId, $lockSlots);
            $poolRecord = $locked[$slotKey] ?? null;
            if ($poolRecord === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_pool_not_found',
                    detail: sprintf('Seat pool "%s" not found for account.', $slotKey),
                );
            }

            $pool = AccountSeatPool::fromRecord($poolRecord);
            $live = $this->allocations->findLiveForPoolOrderedForUpdate($pool->id);
            $actualAssigned = count($live);
            $newEpoch = $pool->poolEpoch + 1;
            $secretKey = ($this->secretKeyProvider)();

            if ($actualAssigned <= $newPurchasedSeats) {
                $updatedPool = $this->pools->savePoolState(
                    poolId: $pool->id,
                    purchasedSeats: $newPurchasedSeats,
                    assignedSeats: $actualAssigned,
                    graceExcessSeats: 0,
                    poolState: AccountSeatPool::STATE_ACTIVE,
                    graceStartedAt: null,
                    graceEndsAt: null,
                    poolEpoch: $newEpoch,
                );

                $reissued = [];
                foreach ($live as $row) {
                    $targetState = $row['state'] === SeatAllocation::STATE_READ_ONLY_EXCESS
                        ? SeatAllocation::STATE_ACTIVE
                        : $row['state'];
                    $proof = $this->signer->signCustodyProof(
                        $row['account_id'],
                        $row['slot_key'],
                        $row['user_id'],
                        $row['id'],
                        $newEpoch,
                        $secretKey,
                    );
                    $reissued[] = $this->allocations->updateStateAndProof(
                        $row['id'],
                        $targetState,
                        $newEpoch,
                        $proof,
                        $this->signingKid,
                    );
                }

                return [
                    'pool' => $updatedPool,
                    'reissued_allocations' => $reissued,
                    'notification' => null,
                ];
            }

            $graceExcess = $actualAssigned - $newPurchasedSeats;
            $graceStartedIso = $nowUtc->format('Y-m-d\TH:i:s\Z');
            $graceEndsIso = $nowUtc->modify(sprintf('+%d days', self::GRACE_PERIOD_DAYS))->format('Y-m-d\TH:i:s\Z');

            $updatedPool = $this->pools->savePoolState(
                poolId: $pool->id,
                purchasedSeats: $newPurchasedSeats,
                assignedSeats: $actualAssigned,
                graceExcessSeats: $graceExcess,
                poolState: AccountSeatPool::STATE_GRACE_OVER_QUOTA,
                graceStartedAt: $graceStartedIso,
                graceEndsAt: $graceEndsIso,
                poolEpoch: $newEpoch,
            );

            // During 14-day grace, all currently assigned seats keep working without interruption.
            $reissued = [];
            foreach ($live as $row) {
                $proof = $this->signer->signCustodyProof(
                    $row['account_id'],
                    $row['slot_key'],
                    $row['user_id'],
                    $row['id'],
                    $newEpoch,
                    $secretKey,
                );
                $reissued[] = $this->allocations->updateStateAndProof(
                    $row['id'],
                    $row['state'],
                    $newEpoch,
                    $proof,
                    $this->signingKid,
                );
            }

            $notification = $this->buildNotification(
                accountId: $accountId,
                slotKey: $slotKey,
                day: 0,
                purchasedSeats: $newPurchasedSeats,
                assignedSeats: $actualAssigned,
                excessSeats: $graceExcess,
                graceEndsAt: $graceEndsIso,
            );
            $this->emitNotification($notification);

            return [
                'pool' => $updatedPool,
                'reissued_allocations' => $reissued,
                'notification' => $notification,
            ];
        });
    }

    /**
     * Enforces Day 14 transition (`grace_over_quota` -> `over_quota_enforced`) on a single pool.
     *
     * Deterministically orders live seats by `is_pinned DESC, seat_ordinal ASC, id ASC FOR UPDATE`:
     * - First `purchased_seats` remain `active`.
     * - Excess `actual_assigned - purchased_seats` become `read_only_excess`.
     *
     * @return array{
     *     transitioned: bool,
     *     pool: AccountSeatPoolRecord,
     *     kept_active: list<SeatAllocationRecord>,
     *     read_only_excess: list<SeatAllocationRecord>,
     *     reissued_allocations: list<SeatAllocationRecord>,
     *     notification: ?array<string, mixed>
     * }
     */
    #[\NoDiscard]
    public function enforceExpiredGraceForPool(
        string $accountId,
        string $slotKey,
        ?DateTimeImmutable $now = null,
    ): array {
        $nowUtc = ($now ?? $this->nowUtc())->setTimezone(new DateTimeZone('UTC'));

        return $this->pools->transaction(function () use ($accountId, $slotKey, $nowUtc): array {
            $lockSlots = $slotKey === ControlPlaneSeatAllocator::BASE_SLOT_KEY
                ? [ControlPlaneSeatAllocator::BASE_SLOT_KEY]
                : [ControlPlaneSeatAllocator::BASE_SLOT_KEY, $slotKey];

            $locked = $this->pools->lockPoolsCanonical($accountId, $lockSlots);
            $poolRecord = $locked[$slotKey] ?? null;
            if ($poolRecord === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'entitlements.seat_pool_not_found',
                    detail: sprintf('Seat pool "%s" not found for grace enforcement.', $slotKey),
                );
            }

            $pool = AccountSeatPool::fromRecord($poolRecord);
            if ($pool->poolState !== AccountSeatPool::STATE_GRACE_OVER_QUOTA || $pool->graceEndsAt === null) {
                return [
                    'transitioned' => false,
                    'pool' => $poolRecord,
                    'kept_active' => [],
                    'read_only_excess' => [],
                    'reissued_allocations' => [],
                    'notification' => null,
                ];
            }

            $graceEnds = new DateTimeImmutable($pool->graceEndsAt);
            if ($nowUtc < $graceEnds) {
                return [
                    'transitioned' => false,
                    'pool' => $poolRecord,
                    'kept_active' => [],
                    'read_only_excess' => [],
                    'reissued_allocations' => [],
                    'notification' => null,
                ];
            }

            // Deterministic survival order: is_pinned DESC, seat_ordinal ASC, id ASC FOR UPDATE.
            $live = $this->allocations->findLiveForPoolOrderedForUpdate($pool->id);
            $actualAssigned = count($live);
            $newEpoch = $pool->poolEpoch + 1;
            $secretKey = ($this->secretKeyProvider)();

            if ($actualAssigned <= $pool->purchasedSeats) {
                $healedPool = $this->pools->savePoolState(
                    poolId: $pool->id,
                    purchasedSeats: $pool->purchasedSeats,
                    assignedSeats: $actualAssigned,
                    graceExcessSeats: 0,
                    poolState: AccountSeatPool::STATE_ACTIVE,
                    graceStartedAt: null,
                    graceEndsAt: null,
                    poolEpoch: $newEpoch,
                );

                $reissued = [];
                foreach ($live as $row) {
                    $proof = $this->signer->signCustodyProof(
                        $row['account_id'],
                        $row['slot_key'],
                        $row['user_id'],
                        $row['id'],
                        $newEpoch,
                        $secretKey,
                    );
                    $reissued[] = $this->allocations->updateStateAndProof(
                        $row['id'],
                        SeatAllocation::STATE_ACTIVE,
                        $newEpoch,
                        $proof,
                        $this->signingKid,
                    );
                }

                return [
                    'transitioned' => true,
                    'pool' => $healedPool,
                    'kept_active' => $reissued,
                    'read_only_excess' => [],
                    'reissued_allocations' => $reissued,
                    'notification' => null,
                ];
            }

            $excessCount = $actualAssigned - $pool->purchasedSeats;
            $updatedPool = $this->pools->savePoolState(
                poolId: $pool->id,
                purchasedSeats: $pool->purchasedSeats,
                assignedSeats: $actualAssigned,
                graceExcessSeats: $excessCount,
                poolState: AccountSeatPool::STATE_OVER_QUOTA_ENFORCED,
                graceStartedAt: $pool->graceStartedAt,
                graceEndsAt: $pool->graceEndsAt,
                poolEpoch: $newEpoch,
            );

            $keptActive = [];
            $readOnlyExcess = [];
            $reissued = [];

            foreach ($live as $index => $row) {
                $targetState = $index < $pool->purchasedSeats
                    ? SeatAllocation::STATE_ACTIVE
                    : SeatAllocation::STATE_READ_ONLY_EXCESS;

                $proof = $this->signer->signCustodyProof(
                    $row['account_id'],
                    $row['slot_key'],
                    $row['user_id'],
                    $row['id'],
                    $newEpoch,
                    $secretKey,
                );

                $updated = $this->allocations->updateStateAndProof(
                    $row['id'],
                    $targetState,
                    $newEpoch,
                    $proof,
                    $this->signingKid,
                );
                $reissued[] = $updated;
                if ($targetState === SeatAllocation::STATE_ACTIVE) {
                    $keptActive[] = $updated;
                } else {
                    $readOnlyExcess[] = $updated;
                }
            }

            $notification = $this->buildNotification(
                accountId: $accountId,
                slotKey: $slotKey,
                day: self::GRACE_PERIOD_DAYS,
                purchasedSeats: $pool->purchasedSeats,
                assignedSeats: $actualAssigned,
                excessSeats: $excessCount,
                graceEndsAt: $pool->graceEndsAt,
            );
            $this->emitNotification($notification);

            return [
                'transitioned' => true,
                'pool' => $updatedPool,
                'kept_active' => $keptActive,
                'read_only_excess' => $readOnlyExcess,
                'reissued_allocations' => $reissued,
                'notification' => $notification,
            ];
        });
    }

    /**
     * Scans all `grace_over_quota` pools past `grace_ends_at` and enforces Day 14 transition.
     *
     * @return array{
     *     processed_count: int,
     *     transitioned_pools: list<AccountSeatPoolRecord>,
     *     read_only_excess_count: int
     * }
     */
    #[\NoDiscard]
    public function enforceAllDuePools(?DateTimeImmutable $now = null, int $limit = 100): array
    {
        $nowUtc = ($now ?? $this->nowUtc())->setTimezone(new DateTimeZone('UTC'));
        $duePools = $this->pools->findDueGracePools($nowUtc->format('Y-m-d\TH:i:s\Z'), $limit);

        $transitioned = [];
        $excessTotal = 0;

        foreach ($duePools as $poolRecord) {
            $result = $this->enforceExpiredGraceForPool($poolRecord['account_id'], $poolRecord['slot_key'], $nowUtc);
            if ($result['transitioned']) {
                $transitioned[] = $result['pool'];
                $excessTotal += count($result['read_only_excess']);
            }
        }

        return [
            'processed_count' => count($duePools),
            'transitioned_pools' => $transitioned,
            'read_only_excess_count' => $excessTotal,
        ];
    }

    /**
     * Evaluates milestone owner reminders for Days `[0, 7, 11, 13, 14]`.
     *
     * @return ?array<string, mixed>
     */
    #[\NoDiscard]
    public function evaluateReminderNotification(AccountSeatPool $pool, ?DateTimeImmutable $now = null): ?array
    {
        if (
            !in_array($pool->poolState, [AccountSeatPool::STATE_GRACE_OVER_QUOTA, AccountSeatPool::STATE_OVER_QUOTA_ENFORCED], true)
            || $pool->graceStartedAt === null
            || $pool->graceEndsAt === null
        ) {
            return null;
        }

        $nowUtc = ($now ?? $this->nowUtc())->setTimezone(new DateTimeZone('UTC'));
        $started = (new DateTimeImmutable($pool->graceStartedAt))->setTimezone(new DateTimeZone('UTC'));
        $elapsedSeconds = $nowUtc->getTimestamp() - $started->getTimestamp();
        if ($elapsedSeconds < 0) {
            return null;
        }

        $elapsedDay = intdiv($elapsedSeconds, 86400);
        if (!in_array($elapsedDay, self::NOTIFICATION_DAYS, true)) {
            return null;
        }

        return $this->buildNotification(
            accountId: $pool->accountId,
            slotKey: $pool->slotKey,
            day: $elapsedDay,
            purchasedSeats: $pool->purchasedSeats,
            assignedSeats: $pool->assignedSeats,
            excessSeats: $pool->graceExcessSeats,
            graceEndsAt: $pool->graceEndsAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildNotification(
        string $accountId,
        string $slotKey,
        int $day,
        int $purchasedSeats,
        int $assignedSeats,
        int $excessSeats,
        string $graceEndsAt,
    ): array {
        return [
            'event_type' => 'entitlements.over_quota_grace_notice',
            'account_id' => $accountId,
            'slot_key' => $slotKey,
            'grace_day' => $day,
            'purchased_seats' => $purchasedSeats,
            'assigned_seats' => $assignedSeats,
            'excess_seats' => $excessSeats,
            'grace_ends_at' => $graceEndsAt,
            'resolution_action' => self::RESOLUTION_ACTION,
            'required_capability' => 'org.seats.manage',
            'data_deleted_bytes' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $notification
     */
    private function emitNotification(array $notification): void
    {
        if ($this->notificationEmitter !== null) {
            ($this->notificationEmitter)($notification);
        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        return ($this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
