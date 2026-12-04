<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use Closure;
use FlexCrm\Modules\VerticalHost\Application\Services\PlacementResolver;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.placements.resolve',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 2000,
    summary: 'Resolve authorized AppPlacements in Tx0 via 5-factor intersection and Redis cluster cache.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/ui/placements', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/ui/placements/resolve', allowedCallers: ['crm', 'files', 'messenger', 'feed', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'vertical_host_resolve_placements',
    description: 'Resolve authorized UI placements for a target slot and optional entity reference.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
final readonly class ResolvePlacementsQuery
{
    /**
     * @param ?Closure(OperationContext, ResolvePlacementsInput): PlacementMatchContext $contextHydrator
     */
    public function __construct(
        private PlacementResolver $resolver,
        private ?Closure $contextHydrator = null,
    ) {}

    #[\NoDiscard]
    public function execute(ResolvePlacementsInput $input, OperationContext $ctx): ResolvePlacementsOutput
    {
        $matchContext = $this->contextHydrator !== null
            ? ($this->contextHydrator)($ctx, $input)
            : new PlacementMatchContext(
                accountId: $ctx->accountId->value,
                actorUserId: $ctx->actorUserId->value,
                activeCompanyId: $ctx->activeCompanyId !== null ? $ctx->activeCompanyId->value : $ctx->accountId->value,
                slot: $input->slot,
                entityRef: $input->entity_ref,
                roleEpoch: max(1, $ctx->policyEpoch),
                appSeatEpoch: max(1, $ctx->policyEpoch),
                activeCapabilities: [],
                assignedAppSlots: $ctx->licensedAppSlots,
                entitledTariffSlots: $ctx->licensedAppSlots,
            );

        $placements = $this->resolver->resolve($matchContext);

        return new ResolvePlacementsOutput(
            placements: $placements,
            totalCount: count($placements),
        );
    }
}
