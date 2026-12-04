<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Application\Services\PlacementResolver;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\Placements\PlacementSlot;

final readonly class ResolveUiPlacementsInput
{
    public function __construct(
        public ?string $slot = null,
        public ?string $targetEntityType = null,
    ) {}
}

final readonly class ResolvedUiPlacementItem
{
    /**
     * @param list<string> $targetEntityTypes
     */
    public function __construct(
        public string $placementId,
        public string $appSlug,
        public string $slot,
        public string $surfaceMode,
        public string $title,
        public string $entrypoint,
        public ?string $requiredAppSlot,
        public ?string $requiredPermission,
        public array $targetEntityTypes,
        public int $sortOrder,
    ) {}
}

final readonly class ResolveUiPlacementsOutput
{
    /**
     * @param list<ResolvedUiPlacementItem> $placements
     */
    public function __construct(
        public string $cacheKey,
        public bool $fromCache,
        public int $roleEpoch,
        public int $appSeatEpoch,
        public array $placements,
    ) {}
}

#[Operation(
    id: 'access.placements.resolve_ui',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Resolve visible UI placements via 5-factor intersection and Redis epoch cache.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/access/ui/placements')]
#[RequiresPermission('vertical_host.placement.read')]
final readonly class ResolveUiPlacementsQuery
{
    public function __construct(
        private PlacementResolver $resolver,
    ) {}

    #[\NoDiscard]
    public function execute(ResolveUiPlacementsInput $in, OperationContext $ctx): ResolveUiPlacementsOutput
    {
        $slotFilter = null;
        if ($in->slot !== null && $in->slot !== '') {
            $slotFilter = PlacementSlot::tryFrom($in->slot);
            if ($slotFilter === null) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'access.invalid_placement_slot',
                    detail: sprintf('Unsupported UI placement slot "%s".', $in->slot),
                    context: ['slot' => $in->slot],
                );
            }
        }

        $result = $this->resolver->resolve(
            accountId: $ctx->accountId->value,
            actorId: $ctx->actorUserId->value,
            activeRoleId: $ctx->activeRoleId?->value,
            slotFilter: $slotFilter,
            targetEntityType: $in->targetEntityType,
            licensedAppSlots: $ctx->licensedAppSlots,
        );

        $items = [];
        foreach ($result['placements'] as $row) {
            $items[] = new ResolvedUiPlacementItem(
                placementId: $row['placement_id'],
                appSlug: $row['app_slug'],
                slot: $row['slot'],
                surfaceMode: $row['surface_mode'],
                title: $row['title'],
                entrypoint: $row['entrypoint'],
                requiredAppSlot: $row['required_app_slot'],
                requiredPermission: $row['required_permission'],
                targetEntityTypes: $row['target_entity_types'],
                sortOrder: $row['sort_order'],
            );
        }

        return new ResolveUiPlacementsOutput(
            cacheKey: $result['cache_key'],
            fromCache: $result['from_cache'],
            roleEpoch: $result['role_epoch'],
            appSeatEpoch: $result['app_seat_epoch'],
            placements: $items,
        );
    }
}
