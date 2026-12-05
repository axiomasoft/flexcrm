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
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks2ActRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\Ks3CertificateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;

final readonly class GetKs2Ks3SummaryInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $siteId,
        #[FromQuery('filter_by')]
        public ?string $filterBy = null,
        #[FromQuery('sort_by')]
        public ?string $sortBy = null,
    ) {}
}

final readonly class GetKs2Ks3SummaryOutput
{
    /**
     * @param list<array<string, string|int>> $ks2Acts
     * @param list<array<string, string|int>> $ks3Certificates
     */
    public function __construct(
        public string $siteId,
        public int $totalKs2NetMinor,
        public int $totalKs2VatMinor,
        public int $totalKs2GrossMinor,
        public array $ks2Acts,
        public array $ks3Certificates,
    ) {}
}

#[Operation(
    id: 'construction.ks2.summary',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Get KS-2 and KS-3 summary for a construction site.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/construction/sites/{id}/ks-summary', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/construction/sites/ks-summary', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'construction_get_ks2_ks3_summary',
    description: 'Get KS-2 acts and KS-3 cumulative summary for a construction site.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.ks2.view', resourceParam: 'siteId', entityType: 'construction.site')]
final readonly class GetKs2Ks3SummaryQuery
{
    /**
     * @param ?Closure(OperationContext): ?string $rolePresetResolver Resolves server-side verified role preset key
     */
    public function __construct(
        private SiteRepository $sites,
        private Ks2ActRepository $ks2Acts,
        private Ks3CertificateRepository $ks3Certificates,
        private SiteContractorRepository $contractors,
        private ?Closure $rolePresetResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetKs2Ks3SummaryInput $input, OperationContext $ctx): GetKs2Ks3SummaryOutput
    {
        $hasInternal = $ctx->hasLicensedAppSlot('app:construction');
        $hasExternal = $ctx->hasLicensedAppSlot('app:construction_external');

        if (! $hasInternal && ! $hasExternal) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Viewing KS-2/KS-3 summary requires an app:construction or app:construction_external seat.',
                httpStatusOverride: 403,
            );
        }

        $isExternalOnly = ! $hasInternal && $hasExternal;
        $rolePreset = $this->rolePresetResolver !== null ? ($this->rolePresetResolver)($ctx) : null;
        $hideInternalCosts = EstimateVolumeGuard::shouldHideInternalCosts($isExternalOnly, $rolePreset);
        if ($hideInternalCosts) {
            foreach ([$input->filterBy, $input->sortBy] as $candidate) {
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

        $acts = $this->ks2Acts->listBySite($ctx->accountId->value, $companyId, $site->id);
        $certs = $this->ks3Certificates->listBySite($ctx->accountId->value, $companyId, $site->id);

        $mappedActs = [];
        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;

        foreach ($acts as $act) {
            if ($isExternalOnly && $act->counterpartyCompanyId !== $contractorCompanyId) {
                continue;
            }
            $sumNet += $act->totalNetMinor;
            $sumVat += $act->totalVatMinor;
            $sumGross += $act->totalGrossMinor;

            $mappedActs[] = [
                'id' => $act->id,
                'act_number' => $act->actNumber,
                'status' => $act->status->value,
                'accounting_direction' => $act->accountingDirection,
                'total_net_minor' => $act->totalNetMinor,
                'total_vat_minor' => $act->totalVatMinor,
                'total_gross_minor' => $act->totalGrossMinor,
            ];
        }

        $mappedCerts = [];
        foreach ($certs as $cert) {
            if ($isExternalOnly && $cert->counterpartyCompanyId !== $contractorCompanyId) {
                continue;
            }
            $mappedCerts[] = [
                'id' => $cert->id,
                'certificate_number' => $cert->certificateNumber,
                'cumulative_since_start_minor' => $cert->cumulativeSinceStartMinor,
                'cumulative_ytd_minor' => $cert->cumulativeYtdMinor,
                'period_gross_minor' => $cert->periodGrossMinor,
            ];
        }

        return new GetKs2Ks3SummaryOutput(
            siteId: $site->id,
            totalKs2NetMinor: $sumNet,
            totalKs2VatMinor: $sumVat,
            totalKs2GrossMinor: $sumGross,
            ks2Acts: $mappedActs,
            ks3Certificates: $mappedCerts,
        );
    }
}
