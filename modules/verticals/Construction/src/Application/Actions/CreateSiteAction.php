<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;

final readonly class CreateSiteInput
{
    public function __construct(
        public string $code,
        public string $name,
        public string $wbsPath,
        public string $siteKind = 'project_site',
        public ?string $parentSiteId = null,
        public ?string $addressText = null,
        public ?string $cadastralNumber = null,
        public ?string $customerCompanyId = null,
        public ?string $dealId = null,
        public int $contractBudgetMinor = 0,
        public int $internalCostCapMinor = 0,
        public string $currency = 'RUB',
        public ?string $plannedStartDate = null,
        public ?string $plannedEndDate = null,
    ) {}
}

final readonly class CreateSiteOutput
{
    public function __construct(
        public string $siteId,
        public string $code,
        public string $wbsPath,
        public string $status,
        public ?string $projectSpaceId,
    ) {}
}

#[Operation(
    id: 'construction.sites.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a construction site with WBS ltree node and optional ProjectSpace link.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/sites', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/construction/sites/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.sites.create')]
final readonly class CreateSiteAction
{
    /**
     * @param ?Closure(ConstructionSite, OperationContext): ?string $projectSpaceProvisioner
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private ?Closure $projectSpaceProvisioner = null,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateSiteInput $input, OperationContext $ctx): CreateSiteOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Creating a construction site requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if (! in_array($input->siteKind, ConstructionSite::SITE_KINDS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_site_kind',
                detail: sprintf('Unsupported site_kind "%s".', $input->siteKind),
            );
        }

        if ($input->contractBudgetMinor < 0 || $input->internalCostCapMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.negative_budget',
                detail: 'Site budget and internal cost cap must be non-negative.',
            );
        }

        $wbs = SiteWbsPath::fromString($input->wbsPath);
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $siteId = UuidV7::generate();

        $startDate = $input->plannedStartDate !== null ? new DateTimeImmutable($input->plannedStartDate, new DateTimeZone('UTC')) : null;
        $endDate = $input->plannedEndDate !== null ? new DateTimeImmutable($input->plannedEndDate, new DateTimeZone('UTC')) : null;

        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_site_dates',
                detail: 'plannedEndDate must not precede plannedStartDate.',
            );
        }

        $site = new ConstructionSite(
            id: $siteId,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            parentSiteId: $input->parentSiteId,
            wbsPath: $wbs,
            code: trim($input->code),
            name: trim($input->name),
            siteKind: $input->siteKind,
            status: 'planning',
            addressText: $input->addressText,
            cadastralNumber: $input->cadastralNumber,
            customerCompanyId: $input->customerCompanyId,
            dealId: $input->dealId,
            projectSpaceId: null,
            contractBudgetMinor: $input->contractBudgetMinor,
            internalCostCapMinor: $input->internalCostCapMinor,
            currency: $input->currency,
            plannedStartDate: $startDate,
            plannedEndDate: $endDate,
            ownerUserId: $ctx->actorUserId->value,
            departmentId: null,
            deptPath: $ctx->orgScopeLtree,
            createdAt: $now,
            updatedAt: $now,
        );

        $projectSpaceId = $this->projectSpaceProvisioner !== null
            ? ($this->projectSpaceProvisioner)($site, $ctx)
            : null;

        if ($projectSpaceId !== null) {
            $site = new ConstructionSite(
                id: $site->id,
                accountId: $site->accountId,
                companyId: $site->companyId,
                parentSiteId: $site->parentSiteId,
                wbsPath: $site->wbsPath,
                code: $site->code,
                name: $site->name,
                siteKind: $site->siteKind,
                status: $site->status,
                addressText: $site->addressText,
                cadastralNumber: $site->cadastralNumber,
                customerCompanyId: $site->customerCompanyId,
                dealId: $site->dealId,
                projectSpaceId: $projectSpaceId,
                contractBudgetMinor: $site->contractBudgetMinor,
                internalCostCapMinor: $site->internalCostCapMinor,
                currency: $site->currency,
                plannedStartDate: $site->plannedStartDate,
                plannedEndDate: $site->plannedEndDate,
                ownerUserId: $site->ownerUserId,
                departmentId: $site->departmentId,
                deptPath: $site->deptPath,
                createdAt: $site->createdAt,
                updatedAt: $site->updatedAt,
            );
        }

        $this->sites->save($site);

        return new CreateSiteOutput(
            siteId: $site->id,
            code: $site->code,
            wbsPath: $site->wbsPath->value,
            status: $site->status,
            projectSpaceId: $site->projectSpaceId,
        );
    }
}
