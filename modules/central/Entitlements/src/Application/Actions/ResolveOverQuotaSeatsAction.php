<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Modules\Entitlements\Application\Services\OverQuotaGraceTransitionService;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ResolveOverQuotaSeatsInput
{
    /**
     * @param list<string> $pinAllocationIds
     * @param list<string> $releaseUserIds
     */
    public function __construct(
        public string $slotKey,
        public array $pinAllocationIds = [],
        public array $releaseUserIds = [],
        public bool $enforceGraceNow = false,
    ) {}
}

final readonly class ResolveOverQuotaSeatsOutput
{
    public function __construct(
        public string $slotKey,
        public int $pinnedCount,
        public int $releasedCount,
        public string $poolState,
        public int $purchasedSeats,
        public int $assignedSeats,
        public int $graceExcessSeats,
        public int $poolEpoch,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.resolve_over_quota',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Resolve over-quota seats by pinning priority holders and/or releasing excess assignments.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entitlements/seats/resolve-over-quota')]
#[ExposeMcp(
    name: 'tariffs_resolve_over_quota_seats',
    description: 'Resolve over-quota seat pools by pinning retained users or releasing excess seats.',
)]
#[RequiresPermission('org.seats.manage')]
final readonly class ResolveOverQuotaSeatsAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
        private OverQuotaGraceTransitionService $graceService,
        private SeatPoolRepository $pools,
    ) {}

    #[\NoDiscard]
    public function execute(ResolveOverQuotaSeatsInput $in, OperationContext $ctx): ResolveOverQuotaSeatsOutput
    {
        $accountId = $ctx->accountId->value;
        $pinnedCount = 0;
        $releasedCount = 0;

        foreach ($in->pinAllocationIds as $allocationId) {
            $pinned = $this->allocator->pinSeat($accountId, $allocationId, true);
            if ($pinned['is_pinned'] === true) {
                ++$pinnedCount;
            }
        }

        foreach ($in->releaseUserIds as $userId) {
            $res = $this->allocator->releaseAppSeat(
                accountId: $accountId,
                userId: $userId,
                appSlot: $in->slotKey,
                reason: 'over_quota_resolution',
            );
            if ($res['released_allocation']['id'] !== '') {
                ++$releasedCount;
            }
        }

        if ($in->enforceGraceNow) {
            $enforced = $this->graceService->enforceExpiredGraceForPool($accountId, $in->slotKey);
            $pool = $enforced['pool'];
        } else {
            $pool = $this->pools->findPool($accountId, $in->slotKey);
        }

        return new ResolveOverQuotaSeatsOutput(
            slotKey: $in->slotKey,
            pinnedCount: $pinnedCount,
            releasedCount: $releasedCount,
            poolState: $pool['pool_state'] ?? 'active',
            purchasedSeats: $pool['purchased_seats'] ?? 0,
            assignedSeats: $pool['assigned_seats'] ?? 0,
            graceExcessSeats: $pool['grace_excess_seats'] ?? 0,
            poolEpoch: $pool['pool_epoch'] ?? 1,
        );
    }
}
