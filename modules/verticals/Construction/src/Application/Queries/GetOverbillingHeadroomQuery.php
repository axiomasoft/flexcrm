<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetOverbillingHeadroomInput
{
    public function __construct(
        public string $estimateItemId,
    ) {}
}

final readonly class GetOverbillingHeadroomOutput
{
    public function __construct(
        public string $estimateItemId,
        public string $authorizedQtyDecimal,
        public string $acceptedCumulativeQtyDecimal,
        public string $remainingHeadroomQtyDecimal,
    ) {}
}

#[Operation(
    id: 'construction.ks2.get_overbilling_headroom',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Compute remaining KS-2 volume headroom against an estimate line item without exceeding budget.',
)]
#[ExposeMcp(
    name: 'construction_get_overbilling_headroom',
    description: 'Read exact decimal remaining quantity headroom before KS-2 overbilling guard triggers.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.ks2.view', resourceParam: 'estimateItemId', entityType: 'construction.estimate_item')]
final readonly class GetOverbillingHeadroomQuery
{
    /**
     * @param ?Closure(string, string, string): array{authorized: string, accepted: string, remaining: string} $headroomReader
     */
    public function __construct(
        private ?Closure $headroomReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetOverbillingHeadroomInput $in, OperationContext $ctx): GetOverbillingHeadroomOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Reading KS-2 headroom requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->headroomReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.headroom_reader_unbound',
                detail: 'Overbilling headroom reader is not bound.',
            );
        }

        $res = ($this->headroomReader)($ctx->accountId->value, $companyId, $in->estimateItemId);

        return new GetOverbillingHeadroomOutput(
            estimateItemId: $in->estimateItemId,
            authorizedQtyDecimal: $res['authorized'],
            acceptedCumulativeQtyDecimal: $res['accepted'],
            remainingHeadroomQtyDecimal: $res['remaining'],
        );
    }
}
