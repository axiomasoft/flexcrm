<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class RevokeAppSeatInput
{
    public function __construct(
        public string $targetUserId,
        public string $slotKey,
        public string $reason = 'admin_revoked',
    ) {}
}

final readonly class RevokeAppSeatOutput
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
    id: 'entitlements.seats.revoke_app',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Revoke a user AppSeat, bump pool_epoch, and re-sign live custody proofs.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entitlements/seats/revoke')]
#[ExposeWire(
    path: '/internal/v1/central/seats/revoke',
    allowedCallers: ['crm', 'ai'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[ExposeMcp(
    name: 'tariffs_revoke_app_seat',
    description: 'Revoke a user application seat, increment pool_epoch, and re-sign remaining custody proofs.',
    destructiveHint: true,
)]
#[RequiresPermission('org.seats.manage')]
final readonly class RevokeAppSeatAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(RevokeAppSeatInput $in, OperationContext $ctx): RevokeAppSeatOutput
    {
        $result = $this->allocator->releaseAppSeat(
            accountId: $ctx->accountId->value,
            userId: $in->targetUserId,
            appSlot: $in->slotKey,
            reason: $in->reason,
        );

        return new RevokeAppSeatOutput(
            releasedAllocationId: $result['released_allocation']['id'],
            slotKey: $result['released_allocation']['slot_key'],
            userId: $result['released_allocation']['user_id'],
            poolEpoch: $result['pool']['pool_epoch'],
            assignedSeats: $result['pool']['assigned_seats'],
            promotedCount: count($result['promoted_allocations']),
        );
    }
}
