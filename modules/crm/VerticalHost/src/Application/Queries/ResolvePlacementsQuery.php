<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Queries;

use Closure;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\PlacementResolver;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
#[RequiresPermission(permissionKey: 'vertical_host.placements.view')]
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
        if ($this->contextHydrator === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Actor AppSeat and capability hydrator is required to resolve placements (CF-11 fail-closed).',
                httpStatusOverride: 403,
            );
        }

        $matchContext = ($this->contextHydrator)($ctx, $input);

        $placements = $this->resolver->resolve($matchContext);

        return new ResolvePlacementsOutput(
            placements: $placements,
            totalCount: count($placements),
        );
    }
}
