<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Modules\Entitlements\Domain\Entities\SeatAllocation;

/**
 * Outbox-driven seat custody reconciler (`S04`, `S05`, `S06`, `ADR-N20`, `ADR-N39`).
 *
 * Reconciles durable tenant `acc_seat_mutation_outbox` intents strictly by `operation_id` after `Tx1` commit:
 * - Confirms pending `reserved_lease` allocations (`reserved_lease` -> `active`).
 * - Handles collision when a 30s lease expired before `Tx0-post` confirmation arrived:
 *   restores an active seat if capacity permits, or returns a deterministic `rollback_tenant_row`
 *   directive with audit callback notification.
 * - Reconciles drift between Control Plane `cp_seat_allocations` and Tenant Plane `access.acc_app_seat_assignments`.
 *
 * @phpstan-import-type SeatAllocationRecord from SeatAllocationRepository
 */
final readonly class SeatCustodyReconcilerService
{
    /**
     * @param ?Closure(string, array<string, mixed>): void $auditRecorder Optional audit callback `(eventName, context)`
     */
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
        private SeatPoolRepository $pools,
        private SeatAllocationRepository $allocations,
        private ?Closure $auditRecorder = null,
    ) {}

    /**
     * Reconciles a single tenant `acc_seat_mutation_outbox` intent by `operation_id`.
     *
     * @param array{
     *     operation_id: string,
     *     account_id: string,
     *     event_type: string,
     *     cp_allocation_id: string,
     *     slot_key: string,
     *     user_id: string,
     *     actor_id: string,
     *     pool_epoch: int
     * } $intent
     * @return array{
     *     operation_id: string,
     *     outcome: 'confirmed'|'already_confirmed'|'restored'|'rollback_tenant_row'|'acknowledged_release',
     *     allocation: ?SeatAllocationRecord,
     *     reissued_allocations: list<SeatAllocationRecord>,
     *     reason: ?string
     * }
     */
    #[\NoDiscard]
    public function reconcileIntentByOperationId(array $intent): array
    {
        $operationId = $intent['operation_id'];
        $accountId = $intent['account_id'];
        $allocationId = $intent['cp_allocation_id'];

        if ($intent['event_type'] === 'seat.custody.released') {
            $existing = $this->allocations->findById($accountId, $allocationId);

            return [
                'operation_id' => $operationId,
                'outcome' => 'acknowledged_release',
                'allocation' => $existing,
                'reissued_allocations' => [],
                'reason' => null,
            ];
        }

        $existing = $this->allocations->findById($accountId, $allocationId);
        if ($existing === null) {
            $this->recordAudit('seat.custody.reconcile_rollback', [
                'operation_id' => $operationId,
                'account_id' => $accountId,
                'cp_allocation_id' => $allocationId,
                'reason' => 'control_plane_allocation_missing',
            ]);

            return [
                'operation_id' => $operationId,
                'outcome' => 'rollback_tenant_row',
                'allocation' => null,
                'reissued_allocations' => [],
                'reason' => 'control_plane_allocation_missing',
            ];
        }

        if ($existing['state'] === SeatAllocation::STATE_ACTIVE || $existing['state'] === SeatAllocation::STATE_READ_ONLY_EXCESS) {
            return [
                'operation_id' => $operationId,
                'outcome' => 'already_confirmed',
                'allocation' => $existing,
                'reissued_allocations' => [],
                'reason' => null,
            ];
        }

        if ($existing['state'] === SeatAllocation::STATE_RESERVED_LEASE) {
            $confirmed = $this->allocator->confirmSeatLease($accountId, $allocationId);

            return [
                'operation_id' => $operationId,
                'outcome' => 'confirmed',
                'allocation' => $confirmed,
                'reissued_allocations' => [],
                'reason' => null,
            ];
        }

        // Collision: lease expired in Control Plane after Tenant Plane committed Tx1.
        if ($existing['release_reason'] === 'lease_expired') {
            try {
                $grant = $this->allocator->assignAppSeat(
                    accountId: $accountId,
                    userId: $intent['user_id'],
                    appSlot: $intent['slot_key'],
                    actorId: $intent['actor_id'],
                    idempotencyKey: 'reconcile:'.$operationId,
                );
                $confirmed = $this->allocator->confirmSeatLease($accountId, $grant['allocation']['id']);

                $this->recordAudit('seat.custody.reconcile_restored', [
                    'operation_id' => $operationId,
                    'account_id' => $accountId,
                    'expired_allocation_id' => $allocationId,
                    'restored_allocation_id' => $confirmed['id'],
                    'slot_key' => $intent['slot_key'],
                ]);

                return [
                    'operation_id' => $operationId,
                    'outcome' => 'restored',
                    'allocation' => $confirmed,
                    'reissued_allocations' => $grant['reissued_allocations'],
                    'reason' => 'lease_expired_restored',
                ];
            } catch (DomainProblem $problem) {
                $this->recordAudit('seat.custody.reconcile_rollback', [
                    'operation_id' => $operationId,
                    'account_id' => $accountId,
                    'cp_allocation_id' => $allocationId,
                    'reason' => $problem->errorCode,
                ]);

                return [
                    'operation_id' => $operationId,
                    'outcome' => 'rollback_tenant_row',
                    'allocation' => $existing,
                    'reissued_allocations' => [],
                    'reason' => $problem->errorCode,
                ];
            }
        }

        $this->recordAudit('seat.custody.reconcile_rollback', [
            'operation_id' => $operationId,
            'account_id' => $accountId,
            'cp_allocation_id' => $allocationId,
            'reason' => $existing['release_reason'] ?? 'allocation_released',
        ]);

        return [
            'operation_id' => $operationId,
            'outcome' => 'rollback_tenant_row',
            'allocation' => $existing,
            'reissued_allocations' => [],
            'reason' => $existing['release_reason'] ?? 'allocation_released',
        ];
    }

    /**
     * Compares authoritative Control Plane live allocations against projected tenant allocation IDs
     * for a `(accountId, slotKey)` pool and returns deterministic sync actions.
     *
     * @param list<string> $tenantLiveAllocationIds
     * @return array{
     *     pool_epoch: int,
     *     missing_in_tenant: list<SeatAllocationRecord>,
     *     orphaned_in_tenant: list<string>,
     *     in_sync: bool
     * }
     */
    #[\NoDiscard]
    public function reconcileSeatCustody(string $accountId, string $slotKey, array $tenantLiveAllocationIds): array
    {
        $pool = $this->pools->findPool($accountId, $slotKey);
        if ($pool === null) {
            return [
                'pool_epoch' => 0,
                'missing_in_tenant' => [],
                'orphaned_in_tenant' => array_values(array_unique($tenantLiveAllocationIds)),
                'in_sync' => $tenantLiveAllocationIds === [],
            ];
        }

        $cpLive = $this->allocations->findLiveForPoolOrderedForUpdate($pool['id']);
        $cpById = [];
        foreach ($cpLive as $row) {
            if ($row['state'] !== SeatAllocation::STATE_RESERVED_LEASE) {
                $cpById[$row['id']] = $row;
            }
        }

        $tenantSet = array_fill_keys($tenantLiveAllocationIds, true);
        $missingInTenant = [];
        foreach ($cpById as $id => $row) {
            if (!isset($tenantSet[$id])) {
                $missingInTenant[] = $row;
            }
        }

        $orphanedInTenant = [];
        foreach (array_unique($tenantLiveAllocationIds) as $tenantId) {
            if (!isset($cpById[$tenantId])) {
                $orphanedInTenant[] = $tenantId;
            }
        }

        return [
            'pool_epoch' => $pool['pool_epoch'],
            'missing_in_tenant' => $missingInTenant,
            'orphaned_in_tenant' => $orphanedInTenant,
            'in_sync' => $missingInTenant === [] && $orphanedInTenant === [],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function recordAudit(string $event, array $context): void
    {
        if ($this->auditRecorder !== null) {
            ($this->auditRecorder)($event, $context);
        }
    }
}
