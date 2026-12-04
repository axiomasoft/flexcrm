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

final readonly class ConfirmSeatLeaseInput
{
    public function __construct(
        public string $allocationId,
    ) {}
}

final readonly class ConfirmSeatLeaseOutput
{
    public function __construct(
        public string $allocationId,
        public string $slotKey,
        public string $userId,
        public string $state,
        public int $poolEpoch,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.confirm_lease',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Confirm a 30s reserved_lease seat allocation after Tenant Plane Tx1 commit.',
)]
#[ExposeWire(
    path: '/internal/v1/central/seats/confirm-lease',
    allowedCallers: ['crm', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.seats_allocate')]
final readonly class ConfirmSeatLeaseAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(ConfirmSeatLeaseInput $in, OperationContext $ctx): ConfirmSeatLeaseOutput
    {
        $confirmed = $this->allocator->confirmSeatLease(
            accountId: $ctx->accountId->value,
            allocationId: $in->allocationId,
        );

        return new ConfirmSeatLeaseOutput(
            allocationId: $confirmed['id'],
            slotKey: $confirmed['slot_key'],
            userId: $confirmed['user_id'],
            state: $confirmed['state'],
            poolEpoch: $confirmed['pool_epoch'],
        );
    }
}
