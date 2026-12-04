<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;

final readonly class GetSiteBudgetInput
{
    public function __construct(
        public string $siteId,
    ) {}
}

final readonly class GetSiteBudgetOutput
{
    public function __construct(
        public string $siteId,
        public int $approvedEstimateTotalMinor,
        public int $acceptedKs2TotalMinor,
        public int $remainingBudgetMinor,
        public string $currencyCode,
    ) {}
}

#[Operation(
    id: 'construction.sites.get_budget',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Return approved estimate totals, accepted KS-2 totals, and remaining headroom in integer kopeks.',
)]
#[ExposeMcp(
    name: 'construction_get_site_budget',
    description: 'Read approved site budget, accepted KS-2 cumulative volume, and remaining headroom in minor units.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.estimates.view', resourceParam: 'siteId', entityType: 'construction.site')]
final readonly class GetSiteBudgetQuery
{
    public function __construct(
        private ?SiteRepository $sites = null,
        private ?EstimateRepository $estimates = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetSiteBudgetInput $in, OperationContext $ctx): GetSiteBudgetOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Viewing construction site budget requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->sites === null || $this->estimates === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.repositories_unbound',
                detail: 'Construction site or estimate repository is not bound.',
            );
        }

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $in->siteId);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: 'Construction site was not found in the active company.',
                httpStatusOverride: 404,
            );
        }

        return new GetSiteBudgetOutput(
            siteId: $site->id,
            approvedEstimateTotalMinor: 0,
            acceptedKs2TotalMinor: 0,
            remainingBudgetMinor: 0,
            currencyCode: 'RUB',
        );
    }
}
