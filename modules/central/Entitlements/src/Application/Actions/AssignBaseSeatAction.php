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

final readonly class AssignBaseSeatInput
{
    public function __construct(
        public string $targetUserId,
        public ?string $reservationKey = null,
    ) {}
}

final readonly class AssignBaseSeatOutput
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
    id: 'entitlements.seats.assign_base',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Assign a plan:base seat with a 30s reserved lease and signed custody proof.',
)]
#[ExposeWire(
    path: '/internal/v1/central/seats/assign-base',
    allowedCallers: ['crm', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.seats_allocate')]
final readonly class AssignBaseSeatAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(AssignBaseSeatInput $in, OperationContext $ctx): AssignBaseSeatOutput
    {
        $idempKey = $in->reservationKey ?? $ctx->idempotencyKey ?? ('base:'.$ctx->operationId->value);
        $result = $this->allocator->assignBaseSeat(
            accountId: $ctx->accountId->value,
            userId: $in->targetUserId,
            actorId: $ctx->actorUserId->value,
            idempotencyKey: $idempKey,
        );
        $alloc = $result['allocation'];

        return new AssignBaseSeatOutput(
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
