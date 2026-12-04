<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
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
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;

final readonly class UpdateSiteWbsInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $siteId,
        public string $wbsPath,
        public ?string $parentSiteId = null,
    ) {}
}

final readonly class UpdateSiteWbsOutput
{
    public function __construct(
        public string $siteId,
        public string $wbsPath,
        public ?string $parentSiteId,
    ) {}
}

#[Operation(
    id: 'construction.sites.update_wbs',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Update WBS ltree path and parent binding of a construction site.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/apps/construction/sites/{id}/wbs', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.sites.edit_wbs', resourceParam: 'siteId', entityType: 'construction.site')]
final readonly class UpdateSiteWbsAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateSiteWbsInput $input, OperationContext $ctx): UpdateSiteWbsOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Updating WBS requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $input->siteId, forUpdate: true);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: sprintf('Construction site "%s" was not found.', $input->siteId),
            );
        }

        $newWbs = SiteWbsPath::fromString($input->wbsPath);
        if ($input->parentSiteId === $site->id) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.wbs_self_parent',
                detail: 'Construction site cannot be its own WBS parent.',
            );
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $updated = $site->withWbs($newWbs, $input->parentSiteId, $now);
        $this->sites->save($updated);

        return new UpdateSiteWbsOutput(
            siteId: $updated->id,
            wbsPath: $updated->wbsPath->value,
            parentSiteId: $updated->parentSiteId,
        );
    }
}
