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
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\ContractorRoleKind;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;

final readonly class AssignExternalContractorInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $siteId,
        public string $contractorCompanyId,
        public string $externalUserId,
        public string $contractorRoleKind = 'subcontractor',
        public ?string $allowedWbsSubtree = null,
    ) {}
}

final readonly class AssignExternalContractorOutput
{
    public function __construct(
        public string $assignmentId,
        public string $siteId,
        public string $externalUserId,
        public string $presetRoleKey,
        public string $resourceRef,
        public ?string $allowedWbsSubtree,
    ) {}
}

#[Operation(
    id: 'construction.contractors.assign_external',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Assign a standalone app:construction_external user to a specific construction site and WBS subtree.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/sites/{id}/contractors', successStatus: 201)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.contractors.manage', resourceParam: 'siteId', entityType: 'construction.site')]
#[RequiresPermission(permissionKey: 'access.assignments.manage')]
final readonly class AssignExternalContractorAction
{
    /**
     * @param ?Closure(string, string): bool $externalSeatChecker Checks `(accountId, externalUserId)` holds `app:construction_external`
     * @param ?Closure(string, string, string, string, string): void $resourceRoleAssigner
     *        Writes `(accountId, companyId, externalUserId, presetRoleKey, resourceRef)` into `access.acc_role_assignments`
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private SiteContractorRepository $contractors,
        private ?Closure $externalSeatChecker = null,
        private ?Closure $resourceRoleAssigner = null,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(AssignExternalContractorInput $input, OperationContext $ctx): AssignExternalContractorOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Assigning external contractors requires an active personal app:construction seat.',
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

        if ($this->externalSeatChecker === null) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'External seat verification port is not configured; failing closed.',
                httpStatusOverride: 403,
            );
        }

        if (! ($this->externalSeatChecker)($ctx->accountId->value, $input->externalUserId)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: sprintf('External user "%s" does not hold an active app:construction_external seat.', $input->externalUserId),
                httpStatusOverride: 403,
            );
        }

        if ($this->resourceRoleAssigner === null) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'construction.role_assignment_unavailable',
                detail: 'Resource role assignment port is not configured; failing closed.',
                httpStatusOverride: 503,
            );
        }

        $roleKind = ContractorRoleKind::from($input->contractorRoleKind);
        $allowedSubtree = $input->allowedWbsSubtree !== null && trim($input->allowedWbsSubtree) !== ''
            ? SiteWbsPath::fromString($input->allowedWbsSubtree)
            : null;

        if ($allowedSubtree !== null && ! $allowedSubtree->isDescendantOf($site->wbsPath)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_wbs_subtree',
                detail: 'allowedWbsSubtree must reside within the target site WBS path.',
            );
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $assignment = new SiteContractorAssignment(
            id: UuidV7::generate(),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            siteId: $site->id,
            contractorCompanyId: $input->contractorCompanyId,
            externalUserId: $input->externalUserId,
            contractorRoleKind: $roleKind,
            allowedWbsSubtree: $allowedSubtree,
            status: 'active',
            assignedBy: $ctx->actorUserId->value,
            assignedAt: $now,
        );

        $this->contractors->save($assignment);

        $presetRoleKey = $roleKind->defaultPresetKey();
        $resourceRef = 'construction.site:'.$site->id;
        ($this->resourceRoleAssigner)(
            $ctx->accountId->value,
            $companyId,
            $input->externalUserId,
            $presetRoleKey,
            $resourceRef,
        );

        return new AssignExternalContractorOutput(
            assignmentId: $assignment->id,
            siteId: $site->id,
            externalUserId: $assignment->externalUserId,
            presetRoleKey: $presetRoleKey,
            resourceRef: $resourceRef,
            allowedWbsSubtree: $assignment->allowedWbsSubtree?->value,
        );
    }
}
