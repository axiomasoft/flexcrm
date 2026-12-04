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

final readonly class ReleaseAllUserSeatsInput
{
    public function __construct(
        public string $targetUserId,
        public string $reason = 'user_deactivated',
    ) {}
}

final readonly class ReleaseAllUserSeatsOutput
{
    /**
     * @param list<string> $releasedSlotKeys
     */
    public function __construct(
        public string $userId,
        public int $releasedCount,
        public int $promotedCount,
        public array $releasedSlotKeys,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.release_all_user',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Atomically release all app seats and plan:base seat held by a terminated or revoked user.',
)]
#[ExposeWire(
    path: '/internal/v1/central/seats/release-all',
    allowedCallers: ['crm', 'central'],
    mutation: true,
    method: HttpMethod::POST,
    minCallerBudgetMs: 201,
    minReceiverBudgetMs: 151,
)]
#[RequiresPermission('wire.central.seats_allocate')]
final readonly class ReleaseAllUserSeatsAction
{
    public function __construct(
        private ControlPlaneSeatAllocator $allocator,
    ) {}

    #[\NoDiscard]
    public function execute(ReleaseAllUserSeatsInput $in, OperationContext $ctx): ReleaseAllUserSeatsOutput
    {
        $result = $this->allocator->releaseAllUserSeats(
            accountId: $ctx->accountId->value,
            userId: $in->targetUserId,
            reason: $in->reason,
        );

        $slots = [];
        foreach ($result['released_allocations'] as $alloc) {
            $slots[] = $alloc['slot_key'];
        }

        return new ReleaseAllUserSeatsOutput(
            userId: $in->targetUserId,
            releasedCount: count($result['released_allocations']),
            promotedCount: count($result['promoted_allocations']),
            releasedSlotKeys: array_values(array_unique($slots)),
        );
    }
}
