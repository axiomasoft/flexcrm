<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;

final readonly class GetSiteDashboardInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $siteId,
    ) {}
}

final readonly class GetSiteDashboardOutput
{
    public function __construct(
        public string $siteId,
        public string $code,
        public string $name,
        public string $wbsPath,
        public string $status,
        public int $contractBudgetMinor,
        public ?int $internalCostCapMinor,
        public int $estimatesCount,
        public int $workOrdersCount,
        public int $ks2ActsCount,
        public int $acceptedKs2GrossMinor,
    ) {}
}

#[Operation(
    id: 'construction.sites.dashboard',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Get site operational dashboard respecting AssignedObject and FLS.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/construction/sites/{id}/dashboard', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.sites.view', resourceParam: 'siteId', entityType: 'construction.site')]
final readonly class GetSiteDashboardQuery
{
    /**
     * @param ?Closure(OperationContext): ?string $rolePresetResolver Resolves server-side verified role preset key
     */
    public function __construct(
        private SiteRepository $sites,
        private EstimateRepository $estimates,
        private WorkOrderRepository $workOrders,
        private Ks2ActRepository $ks2Acts,
        private SiteContractorRepository $contractors,
        private ?Closure $rolePresetResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetSiteDashboardInput $input, OperationContext $ctx): GetSiteDashboardOutput
    {
        $hasInternal = $ctx->hasLicensedAppSlot('app:construction');
        $hasExternal = $ctx->hasLicensedAppSlot('app:construction_external');

        if (! $hasInternal && ! $hasExternal) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Viewing site dashboard requires an app:construction or app:construction_external seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $input->siteId);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: sprintf('Construction site "%s" was not found.', $input->siteId),
            );
        }

        $isExternalOnly = ! $hasInternal && $hasExternal;
        $rolePreset = $this->rolePresetResolver !== null ? ($this->rolePresetResolver)($ctx) : null;
        $hideInternalCosts = EstimateVolumeGuard::shouldHideInternalCosts($isExternalOnly, $rolePreset);

        $contractorCompanyId = null;
        if ($isExternalOnly) {
            $assignment = $this->contractors->findActiveAssignment($ctx->accountId->value, $companyId, $site->id, $ctx->actorUserId->value);
            if ($assignment === null || ! $assignment->allowsWbsPath($site->wbsPath)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.assigned_object_denied',
                    detail: 'External contractor is not assigned to this construction site.',
                    httpStatusOverride: 403,
                );
            }
            $contractorCompanyId = $assignment->contractorCompanyId;
        }

        $siteEstimates = $isExternalOnly ? [] : $this->estimates->listBySite($ctx->accountId->value, $companyId, $site->id);
        $allOrders = $this->workOrders->listBySite($ctx->accountId->value, $companyId, $site->id);
        $allActs = $this->ks2Acts->listBySite($ctx->accountId->value, $companyId, $site->id);

        if ($isExternalOnly) {
            $siteOrders = [];
            $contractBudgetMinor = 0;
            foreach ($allOrders as $order) {
                if ($order->assigneeUserId === $ctx->actorUserId->value) {
                    $siteOrders[] = $order;
                    $contractBudgetMinor += $order->plannedAmountMinor;
                }
            }

            $siteActs = [];
            foreach ($allActs as $act) {
                if ($act->counterpartyCompanyId === $contractorCompanyId) {
                    $siteActs[] = $act;
                }
            }
        } else {
            $siteOrders = $allOrders;
            $siteActs = $allActs;
            $contractBudgetMinor = $site->contractBudgetMinor;
        }

        $acceptedGross = 0;
        foreach ($siteActs as $act) {
            if ($act->status === KsDocumentStatus::AcceptedFinal) {
                $acceptedGross += $act->totalGrossMinor;
            }
        }

        return new GetSiteDashboardOutput(
            siteId: $site->id,
            code: $site->code,
            name: $site->name,
            wbsPath: $site->wbsPath->value,
            status: $site->status,
            contractBudgetMinor: $contractBudgetMinor,
            internalCostCapMinor: $hideInternalCosts ? null : $site->internalCostCapMinor,
            estimatesCount: count($siteEstimates),
            workOrdersCount: count($siteOrders),
            ks2ActsCount: count($siteActs),
            acceptedKs2GrossMinor: $acceptedGross,
        );
    }
}
