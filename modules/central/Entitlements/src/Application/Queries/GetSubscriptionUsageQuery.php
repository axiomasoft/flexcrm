<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Queries;

use FlexCrm\Modules\Entitlements\Domain\Contracts\SeatPoolRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetSubscriptionUsageInput
{
    public function __construct(
        public ?string $slotKey = null,
    ) {}
}

final readonly class SeatPoolUsageItem
{
    public function __construct(
        public string $slotKey,
        public string $editionCode,
        public string $licensingMode,
        public string $seatDependency,
        public int $purchasedSeats,
        public int $assignedSeats,
        public int $availableSeats,
        public int $graceExcessSeats,
        public string $poolState,
        public ?string $graceEndsAt,
        public int $poolEpoch,
    ) {}
}

final readonly class GetSubscriptionUsageOutput
{
    /**
     * @param list<SeatPoolUsageItem> $pools
     */
    public function __construct(
        public array $pools,
        public int $totalPurchasedSeats,
        public int $totalAssignedSeats,
        public bool $hasOverQuotaPools,
    ) {}
}

#[Operation(
    id: 'entitlements.subscription.get_usage',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read active subscription seat pools, purchased vs assigned seats, grace state, and epochs.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/entitlements/subscription/usage')]
#[ExposeMcp(
    name: 'tariffs_get_subscription_usage',
    description: 'Read current account subscription seat pool usage, purchased quotas, and over-quota grace status.',
    readOnlyHint: true,
)]
#[RequiresPermission('entitlements.subscription.read')]
final readonly class GetSubscriptionUsageQuery
{
    public function __construct(
        private SeatPoolRepository $pools,
    ) {}

    #[\NoDiscard]
    public function execute(GetSubscriptionUsageInput $in, OperationContext $ctx): GetSubscriptionUsageOutput
    {
        $accountId = $ctx->accountId->value;
        $poolMap = ($in->slotKey !== null && $in->slotKey !== '')
            ? (($single = $this->pools->findPool($accountId, $in->slotKey)) !== null ? [$in->slotKey => $single] : [])
            : $this->pools->findAllPoolsForAccount($accountId);

        ksort($poolMap, SORT_STRING);

        $items = [];
        $totalPurchased = 0;
        $totalAssigned = 0;
        $hasOverQuota = false;

        foreach ($poolMap as $record) {
            $available = max(0, $record['purchased_seats'] - $record['assigned_seats']);
            $totalPurchased += $record['purchased_seats'];
            $totalAssigned += $record['assigned_seats'];
            if (in_array($record['pool_state'], ['grace_over_quota', 'over_quota_enforced'], true) || $record['grace_excess_seats'] > 0) {
                $hasOverQuota = true;
            }

            $items[] = new SeatPoolUsageItem(
                slotKey: $record['slot_key'],
                editionCode: $record['edition_code'],
                licensingMode: $record['licensing_mode'],
                seatDependency: $record['seat_dependency'],
                purchasedSeats: $record['purchased_seats'],
                assignedSeats: $record['assigned_seats'],
                availableSeats: $available,
                graceExcessSeats: $record['grace_excess_seats'],
                poolState: $record['pool_state'],
                graceEndsAt: $record['grace_ends_at'],
                poolEpoch: $record['pool_epoch'],
            );
        }

        return new GetSubscriptionUsageOutput(
            pools: $items,
            totalPurchasedSeats: $totalPurchased,
            totalAssignedSeats: $totalAssigned,
            hasOverQuotaPools: $hasOverQuota,
        );
    }
}
