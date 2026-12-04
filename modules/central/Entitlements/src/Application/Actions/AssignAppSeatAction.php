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

final readonly class AssignAppSeatInput
{
    public function __construct(
        public string $targetUserId,
        public string $slotKey,
        public ?string $reservationKey = null,
    ) {}
}

final readonly class AssignAppSeatOutput
{
    public function __construct(
        public string $allocationId,
        public string $slotKey,
        public string $userId,
        public int $seatOrdinal,
        public string $state,
        public int $poolEpoch,
        public string $custodyProofBase64,
        public string $signingKid,
        public int $leaseTtlSeconds,
        public bool $idempotentReplay,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.assign_app',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Assign a personal AppSeat to a user with serialized custody lock and Ed25519 proof.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/entitlements/seats/assign')]
#[ExposeWire(
    path: '/internal/v1/central/seats/assign',
    allowedCallers: ['crm', 'ai'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[ExposeMcp(
    name: 'tariffs_assign_app_seat',
    description: 'Assign an application seat slot to a user under serialized custody and ConfirmationGate protection.',
)]
#[RequiresPermission('org.seats.manage')]
final readonly class AssignAppSeatAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(AssignAppSeatInput $in, OperationContext $ctx): AssignAppSeatOutput
    {
        $idempKey = $in->reservationKey ?? $ctx->idempotencyKey ?? ('assign:'.$ctx->operationId->value);
        $result = $this->allocator->assignAppSeat(
            accountId: $ctx->accountId->value,
            userId: $in->targetUserId,
            appSlot: $in->slotKey,
            actorId: $ctx->actorUserId->value,
            idempotencyKey: $idempKey,
        );
        $alloc = $result['allocation'];

        return new AssignAppSeatOutput(
            allocationId: $alloc['id'],
            slotKey: $alloc['slot_key'],
            userId: $alloc['user_id'],
            seatOrdinal: $alloc['seat_ordinal'],
            state: $alloc['state'],
            poolEpoch: $result['pool']['pool_epoch'],
            custodyProofBase64: base64_encode($alloc['custody_proof']),
            signingKid: $alloc['signing_kid'],
            leaseTtlSeconds: $result['lease_ttl_seconds'],
            idempotentReplay: $result['idempotent_replay'],
        );
    }
}
