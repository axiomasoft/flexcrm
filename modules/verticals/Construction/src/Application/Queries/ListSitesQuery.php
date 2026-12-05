<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;

final readonly class ListSitesInput
{
    public function __construct(
        #[FromQuery('status')]
        public ?string $status = null,
        #[FromQuery('filter_by')]
        public ?string $filterBy = null,
        #[FromQuery('sort_by')]
        public ?string $sortBy = null,
    ) {}
}

final readonly class ListSitesOutput
{
    /**
     * @param list<array<string, string|int|null>> $sites
     */
    public function __construct(
        public array $sites,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'construction.sites.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'List visible construction sites respecting AssignedObject scope and FLS on internal_cost_cap_minor.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/construction/sites', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/construction/sites/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'construction_list_sites',
    description: 'List construction sites visible to the caller (respects DataScope::AssignedObject and FLS).',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.sites.view')]
final readonly class ListSitesQuery
{
    /**
     * @param ?Closure(OperationContext): ?string $rolePresetResolver Resolves server-side verified role preset key
     */
    public function __construct(
        private SiteRepository $sites,
        private SiteContractorRepository $contractors,
        private ?Closure $rolePresetResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListSitesInput $input, OperationContext $ctx): ListSitesOutput
    {
        $hasInternal = $ctx->hasLicensedAppSlot('app:construction');
        $hasExternal = $ctx->hasLicensedAppSlot('app:construction_external');

        if (! $hasInternal && ! $hasExternal) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Listing construction sites requires an app:construction or app:construction_external seat.',
                httpStatusOverride: 403,
            );
        }

        $isExternalOnly = ! $hasInternal && $hasExternal;
        $rolePreset = $this->rolePresetResolver !== null ? ($this->rolePresetResolver)($ctx) : null;
        $hideInternalCosts = EstimateVolumeGuard::shouldHideInternalCosts($isExternalOnly, $rolePreset);
        $this->assertNoFlsOracle($input->filterBy, $input->sortBy, $hideInternalCosts);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $rows = [];
        if ($isExternalOnly) {
            $assignments = $this->contractors->listActiveForUser($ctx->accountId->value, $companyId, $ctx->actorUserId->value);
            $bySiteId = [];
            foreach ($assignments as $a) {
                $bySiteId[$a->siteId] = $a;
            }
            $candidates = $this->sites->listByIds($ctx->accountId->value, $companyId, array_keys($bySiteId), $input->status);
            foreach ($candidates as $site) {
                $assignment = $bySiteId[$site->id] ?? null;
                if ($assignment !== null && $assignment->allowsWbsPath($site->wbsPath)) {
                    $rows[] = $site;
                }
            }
        } else {
            $rows = $this->sites->listForCompany($ctx->accountId->value, $companyId, $input->status);
        }

        $projected = [];
        foreach ($rows as $site) {
            $projected[] = [
                'id' => $site->id,
                'code' => $site->code,
                'name' => $site->name,
                'wbs_path' => $site->wbsPath->value,
                'site_kind' => $site->siteKind,
                'status' => $site->status,
                'contract_budget_minor' => $site->contractBudgetMinor,
                'internal_cost_cap_minor' => $hideInternalCosts ? null : $site->internalCostCapMinor,
                'currency' => $site->currency,
            ];
        }

        return new ListSitesOutput(
            sites: $projected,
            totalCount: count($projected),
        );
    }

    private function assertNoFlsOracle(?string $filterBy, ?string $sortBy, bool $hideInternalCosts): void
    {
        if (! $hideInternalCosts) {
            return;
        }

        foreach ([$filterBy, $sortBy] as $candidate) {
            if ($candidate !== null && in_array(strtolower(trim($candidate)), EstimateVolumeGuard::HIDDEN_INTERNAL_COST_FIELDS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.fls_oracle_blocked',
                    detail: sprintf('Filtering or sorting by FLS-hidden field "%s" is blocked.', $candidate),
                    httpStatusOverride: 403,
                );
            }
        }
    }
}
