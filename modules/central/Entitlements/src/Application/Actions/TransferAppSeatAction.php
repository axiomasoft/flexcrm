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

final readonly class TransferAppSeatInput
{
    public function __construct(
        public string $fromUserId,
        public string $toUserId,
        public string $slotKey,
        public ?string $reservationKey = null,
    ) {}
}

final readonly class TransferAppSeatOutput
{
    public function __construct(
        public string $newAllocationId,
        public string $releasedAllocationId,
        public string $slotKey,
        public string $fromUserId,
        public string $toUserId,
        public int $transferredOrdinal,
        public int $poolEpoch,
        public string $custodyProofBase64,
        public int $leaseTtlSeconds,
        public bool $idempotentReplay,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.transfer_app',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Atomically transfer an AppSeat between two users at full pool capacity preserving seat_ordinal.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entitlements/seats/transfer')]
#[ExposeWire(
    path: '/internal/v1/central/seats/transfer',
    allowedCallers: ['crm', 'ai'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[ExposeMcp(
    name: 'tariffs_transfer_app_seat',
    description: 'Atomically transfer an application seat from one user to another preserving seat_ordinal with zero gap.',
)]
#[RequiresPermission('org.seats.manage')]
final readonly class TransferAppSeatAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(TransferAppSeatInput $in, OperationContext $ctx): TransferAppSeatOutput
    {
        $idempKey = $in->reservationKey ?? $ctx->idempotencyKey ?? ('transfer:'.$ctx->operationId->value);
        $result = $this->allocator->transferAppSeat(
            accountId: $ctx->accountId->value,
            fromUserId: $in->fromUserId,
            toUserId: $in->toUserId,
            appSlot: $in->slotKey,
            actorId: $ctx->actorUserId->value,
            idempotencyKey: $idempKey,
        );

        return new TransferAppSeatOutput(
            newAllocationId: $result['allocation']['id'],
            releasedAllocationId: $result['released_allocation']['id'],
            slotKey: $result['allocation']['slot_key'],
            fromUserId: $in->fromUserId,
            toUserId: $result['allocation']['user_id'],
            transferredOrdinal: $result['transferred_ordinal'],
            poolEpoch: $result['pool']['pool_epoch'],
            custodyProofBase64: base64_encode($result['allocation']['custody_proof']),
            leaseTtlSeconds: $result['lease_ttl_seconds'],
            idempotentReplay: $result['idempotent_replay'],
        );
    }
}
