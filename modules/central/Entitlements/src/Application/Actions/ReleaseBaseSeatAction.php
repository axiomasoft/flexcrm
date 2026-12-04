<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ReleaseBaseSeatInput
{
    public function __construct(
        public string $targetUserId,
        public string $reason = 'admin_revoked',
    ) {}
}

final readonly class ReleaseBaseSeatOutput
{
    public function __construct(
        public string $releasedAllocationId,
        public string $slotKey,
        public string $userId,
        public int $poolEpoch,
        public int $assignedSeats,
        public int $promotedCount,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.release_base',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Release a plan:base seat when no dependent app seats remain attached.',
)]
#[ExposeWire(
    path: '/internal/v1/central/seats/release-base',
    allowedCallers: ['crm', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.seats_allocate')]
final readonly class ReleaseBaseSeatAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(ReleaseBaseSeatInput $in, OperationContext $ctx): ReleaseBaseSeatOutput
    {
        $result = $this->allocator->releaseBaseSeat(
            accountId: $ctx->accountId->value,
            userId: $in->targetUserId,
            reason: $in->reason,
        );

        return new ReleaseBaseSeatOutput(
            releasedAllocationId: $result['released_allocation']['id'],
            slotKey: $result['released_allocation']['slot_key'],
            userId: $result['released_allocation']['user_id'],
            poolEpoch: $result['pool']['pool_epoch'],
            assignedSeats: $result['pool']['assigned_seats'],
            promotedCount: count($result['promoted_allocations']),
        );
    }
}
