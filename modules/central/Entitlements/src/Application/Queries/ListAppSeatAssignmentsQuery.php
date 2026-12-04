<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Queries;

use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListAppSeatAssignmentsInput
{
    public function __construct(
        public ?string $slotKey = null,
        public ?string $targetUserId = null,
    ) {}
}

final readonly class AppSeatAssignmentItem
{
    public function __construct(
        public string $allocationId,
        public string $slotKey,
        public string $userId,
        public int $seatOrdinal,
        public string $state,
        public bool $isPinned,
        public int $poolEpoch,
        public string $assignedBy,
    ) {}
}

final readonly class ListAppSeatAssignmentsOutput
{
    /**
     * @param list<AppSeatAssignmentItem> $assignments
     */
    public function __construct(
        public array $assignments,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'entitlements.seats.list_assignments',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List live AppSeat assignments across seat pools for the account.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/entitlements/seats')]
#[ExposeMcp(
    name: 'tariffs_list_app_seat_assignments',
    description: 'List live per-user AppSeat assignments, seat ordinals, pin flags, and pool epochs.',
    readOnlyHint: true,
)]
#[RequiresPermission('org.seats.read')]
final readonly class ListAppSeatAssignmentsQuery
{
    public function __construct(
        private SeatPoolRepository $pools,
        private SeatAllocationRepository $allocations,
    ) {}

    #[\NoDiscard]
    public function execute(ListAppSeatAssignmentsInput $in, OperationContext $ctx): ListAppSeatAssignmentsOutput
    {
        $accountId = $ctx->accountId->value;
        $records = [];

        if ($in->targetUserId !== null && $in->targetUserId !== '') {
            foreach ($this->allocations->findLiveForUser($accountId, $in->targetUserId) as $row) {
                if ($in->slotKey !== null && $in->slotKey !== '' && $row['slot_key'] !== $in->slotKey) {
                    continue;
                }
                $records[] = $row;
            }
        } else {
            $poolMap = ($in->slotKey !== null && $in->slotKey !== '')
                ? (($single = $this->pools->findPool($accountId, $in->slotKey)) !== null ? [$in->slotKey => $single] : [])
                : $this->pools->findAllPoolsForAccount($accountId);

            ksort($poolMap, SORT_STRING);
            foreach ($poolMap as $pool) {
                foreach ($this->allocations->findLiveForPoolOrderedForUpdate($pool['id']) as $row) {
                    $records[] = $row;
                }
            }
        }

        $items = [];
        foreach ($records as $row) {
            $items[] = new AppSeatAssignmentItem(
                allocationId: $row['id'],
                slotKey: $row['slot_key'],
                userId: $row['user_id'],
                seatOrdinal: $row['seat_ordinal'],
                state: $row['state'],
                isPinned: $row['is_pinned'],
                poolEpoch: $row['pool_epoch'],
                assignedBy: $row['assigned_by'],
            );
        }

        return new ListAppSeatAssignmentsOutput(
            assignments: $items,
            totalCount: count($items),
        );
    }
}
