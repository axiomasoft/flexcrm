<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Verticals\Construction\Application\Actions\AssignExternalContractorAction;
use FlexCrm\Verticals\Construction\Application\Actions\AssignExternalContractorInput;
use FlexCrm\Verticals\Construction\Application\Actions\CreateSiteAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateSiteInput;
use FlexCrm\Verticals\Construction\Application\Actions\CreateWorkOrderAction;
use FlexCrm\Verticals\Construction\Application\Actions\CreateWorkOrderInput;
use FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateAction;
use FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateInput;
use FlexCrm\Verticals\Construction\Application\Actions\ImportEstimateLineInput;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitWorkOrderProgressAction;
use FlexCrm\Verticals\Construction\Application\Actions\SubmitWorkOrderProgressInput;
use FlexCrm\Verticals\Construction\Application\Queries\GetEstimateDetailsInput;
use FlexCrm\Verticals\Construction\Application\Queries\GetEstimateDetailsQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetKs2Ks3SummaryInput;
use FlexCrm\Verticals\Construction\Application\Queries\GetKs2Ks3SummaryQuery;
use FlexCrm\Verticals\Construction\Application\Queries\GetSiteDashboardInput;
use FlexCrm\Verticals\Construction\Application\Queries\GetSiteDashboardQuery;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesInput;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesQuery;
use FlexCrm\Verticals\Construction\Application\Queries\ListWorkOrdersInput;
use FlexCrm\Verticals\Construction\Application\Queries\ListWorkOrdersQuery;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\ContractorRoleKind;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgEstimateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgKs2ActRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgKs3CertificateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgSiteContractorRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgSiteRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgWorkOrderRepository;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/testing/tests/bootstrap.php';
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Json/JcsDigest.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/kernel/src/Database/RlsPolicyBuilder.php',
    '/packages/kernel/src/Database/FlexTenantMigration.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Events/Finance/VatRateCode.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/FromRoute.php',
    '/packages/sdk/src/Attributes/FromQuery.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Access/FieldAccessMode.php',
    '/packages/sdk/src/Access/PermissionDefinition.php',
    '/packages/sdk/src/Access/RolePresetGrant.php',
    '/packages/sdk/src/Access/PermissionCatalogContributor.php',
    '/packages/sdk/src/Operations/OperationContext.php',
] as $relFile) {
    if (is_file($repoRoot.$relFile)) {
        require_once $repoRoot.$relFile;
    }
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/ValueObjects/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/Entities/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/Contracts/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Domain/Policies/*.php') ?: [] as $f) {
    require_once $f;
}
foreach (glob($repoRoot.'/modules/verticals/Construction/src/Infrastructure/Persistence/*.php') ?: [] as $f) {
    require_once $f;
}
foreach ([
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionPermissionCatalog.php',
    '/modules/verticals/Construction/src/Application/Actions/CreateSiteAction.php',
    '/modules/verticals/Construction/src/Application/Actions/ImportEstimateAction.php',
    '/modules/verticals/Construction/src/Application/Actions/CreateWorkOrderAction.php',
    '/modules/verticals/Construction/src/Application/Actions/SubmitWorkOrderProgressAction.php',
    '/modules/verticals/Construction/src/Application/Actions/AssignExternalContractorAction.php',
    '/modules/verticals/Construction/src/Application/Queries/ListSitesQuery.php',
    '/modules/verticals/Construction/src/Application/Queries/ListWorkOrdersQuery.php',
    '/modules/verticals/Construction/src/Application/Queries/GetSiteDashboardQuery.php',
    '/modules/verticals/Construction/src/Application/Queries/GetEstimateDetailsQuery.php',
    '/modules/verticals/Construction/src/Application/Queries/GetKs2Ks3SummaryQuery.php',
] as $relFile) {
    require_once $repoRoot.$relFile;
}

final class ConstructionExternalSubcontractorIsolationTest extends TestCase
{
    private string $accountId = '';
    private string $companyId = '';
    private string $internalUserId = '';
    private string $externalUserId = '';
    private string $contractorCompanyId = '';
    private string $otherContractorCompanyId = '';
    private string $roleId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->accountId = UuidV7::generate();
        $this->companyId = UuidV7::generate();
        $this->internalUserId = UuidV7::generate();
        $this->externalUserId = UuidV7::generate();
        $this->contractorCompanyId = UuidV7::generate();
        $this->otherContractorCompanyId = UuidV7::generate();
        $this->roleId = UuidV7::generate();
    }

    #[Test]
    public function allowsStandaloneExternalSeatToReportProgressOnAssignedSiteOnly(): void
    {
        $conn = $this->createConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $ks2Acts = new PgKs2ActRepository($conn);
        $ks3Certs = new PgKs3CertificateRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-05T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;
        $runSuffix = substr(UuidV7::generate(), -8);

        $internalCtx = $this->makeContext($this->internalUserId, ['plan:base', 'app:construction']);
        $assignedSite = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-EXT-1-'.$runSuffix,
            name: 'Assigned Tower',
            wbsPath: 'tower_1.sec_a',
            contractBudgetMinor: 5_000_000_00,
            internalCostCapMinor: 3_500_000_00,
        ), $internalCtx);

        $estOut = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $assignedSite->siteId,
            estimateNumber: 'LS-EXT-01-'.$runSuffix,
            title: 'Facade Works',
            methodology: EstimateMethodology::Commercial->value,
            priceLevelQuarter: '2026-Q4',
            internalMarginMinor: 1_200_000_00,
            items: [
                new ImportEstimateLineInput(
                    'S1', 1, 'FAC-01', 'work', 'Facade cladding', '055', 'м2', '200.000000', 2500_00, internalUnitCostMinor: 1800_00
                ),
            ],
        ), $internalCtx);

        $woOut = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            siteId: $assignedSite->siteId,
            estimateId: $estOut->estimateId,
            orderNumber: 'WO-EXT-01-'.$runSuffix,
            title: 'Cladding Section A',
            assigneeUserId: $this->externalUserId,
            supervisorUserId: $this->internalUserId,
            plannedStartDate: '2026-11-01',
            plannedEndDate: '2026-11-30',
            plannedAmountMinor: 500_000_00,
            contractorCompanyId: $this->contractorCompanyId,
        ), $internalCtx);

        // Second work order on same site belonging to another assignee must be excluded from external dashboard & list
        $_otherWo = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            siteId: $assignedSite->siteId,
            estimateId: $estOut->estimateId,
            orderNumber: 'WO-INT-02-'.$runSuffix,
            title: 'Internal Core Works',
            assigneeUserId: $this->internalUserId,
            supervisorUserId: $this->internalUserId,
            plannedStartDate: '2026-11-01',
            plannedEndDate: '2026-11-30',
            plannedAmountMinor: 900_000_00,
            contractorCompanyId: $this->otherContractorCompanyId,
        ), $internalCtx);

        // KS-2 acts on same site: one for this contractor, one for another contractor
        $ks2Acts->save($this->makeFinalKs2Act(
            siteId: $assignedSite->siteId,
            estimateId: $estOut->estimateId,
            actNumber: 'KS2-EXT-1-'.$runSuffix,
            counterpartyCompanyId: $this->contractorCompanyId,
            grossMinor: 122_000_00,
            now: $now,
        ));
        $ks2Acts->save($this->makeFinalKs2Act(
            siteId: $assignedSite->siteId,
            estimateId: $estOut->estimateId,
            actNumber: 'KS2-OTH-2-'.$runSuffix,
            counterpartyCompanyId: $this->otherContractorCompanyId,
            grossMinor: 700_000_00,
            now: $now,
        ));

        // Fail-closed checks on AssignExternalContractorAction: missing or false seat checker -> 403; missing role assigner -> 503
        $assignInput = new AssignExternalContractorInput(
            siteId: $assignedSite->siteId,
            contractorCompanyId: $this->contractorCompanyId,
            externalUserId: $this->externalUserId,
            contractorRoleKind: 'subcontractor',
            allowedWbsSubtree: 'tower_1.sec_a',
        );

        try {
            $_ = (new AssignExternalContractorAction($sites, $contractors, clock: $clock))
                ->execute($assignInput, $internalCtx);
            self::fail('Expected 403 entitlements.app_seat_required when externalSeatChecker is null.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        try {
            $_ = (new AssignExternalContractorAction(
                sites: $sites,
                contractors: $contractors,
                externalSeatChecker: static fn (string $acc, string $extUser): bool => false,
                resourceRoleAssigner: static function (string $acc, string $comp, string $extUser, string $presetKey, string $resRef): void {},
                clock: $clock,
            ))->execute($assignInput, $internalCtx);
            self::fail('Expected 403 entitlements.app_seat_required when externalSeatChecker returns false.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        try {
            $_ = (new AssignExternalContractorAction(
                sites: $sites,
                contractors: $contractors,
                externalSeatChecker: fn (string $acc, string $extUser): bool => $extUser === $this->externalUserId,
                resourceRoleAssigner: null,
                clock: $clock,
            ))->execute($assignInput, $internalCtx);
            self::fail('Expected 503 construction.role_assignment_unavailable when resourceRoleAssigner is null.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.role_assignment_unavailable', $problem->errorCode);
            self::assertSame(503, $problem->httpStatus());
        }

        /** @var list<array<string, string>> $assignedRoles */
        $assignedRoles = [];
        $assignOut = (new AssignExternalContractorAction(
            sites: $sites,
            contractors: $contractors,
            externalSeatChecker: fn (string $acc, string $extUser): bool => $extUser === $this->externalUserId,
            resourceRoleAssigner: static function (string $acc, string $comp, string $extUser, string $presetKey, string $resRef) use (&$assignedRoles): void {
                $assignedRoles[] = [
                    'user' => $extUser,
                    'preset' => $presetKey,
                    'resource_ref' => $resRef,
                ];
            },
            clock: $clock,
        ))->execute($assignInput, $internalCtx);

        self::assertSame('construction.subcontractor_foreman', $assignOut->presetRoleKey);
        self::assertSame('construction.site:'.$assignedSite->siteId, $assignOut->resourceRef);
        self::assertCount(1, $assignedRoles);

        // External user holds ONLY app:construction_external (NO plan:base!)
        $externalCtx = $this->makeContext($this->externalUserId, ['app:construction_external']);

        $visibleSites = (new ListSitesQuery($sites, $contractors))->execute(new ListSitesInput(), $externalCtx);
        self::assertSame(1, $visibleSites->totalCount);
        self::assertSame($assignedSite->siteId, $visibleSites->sites[0]['id']);
        self::assertNull($visibleSites->sites[0]['internal_cost_cap_minor'], 'FLS Hidden must redact internal_cost_cap_minor.');

        $visibleOrders = (new ListWorkOrdersQuery($sites, $workOrders, $contractors))
            ->execute(new ListWorkOrdersInput($assignedSite->siteId), $externalCtx);
        self::assertSame(1, $visibleOrders->totalCount);
        self::assertSame($woOut->workOrderId, $visibleOrders->workOrders[0]['id']);

        // GetSiteDashboardQuery scopes counts, contractBudgetMinor, and acceptedKs2GrossMinor to external contractor only
        $extDash = (new GetSiteDashboardQuery($sites, $estimates, $workOrders, $ks2Acts, $contractors))
            ->execute(new GetSiteDashboardInput($assignedSite->siteId), $externalCtx);
        self::assertSame(0, $extDash->estimatesCount);
        self::assertSame(1, $extDash->workOrdersCount);
        self::assertSame(500_000_00, $extDash->contractBudgetMinor);
        self::assertSame(1, $extDash->ks2ActsCount);
        self::assertSame(122_000_00, $extDash->acceptedKs2GrossMinor);
        self::assertNull($extDash->internalCostCapMinor);

        // GetKs2Ks3SummaryQuery scopes KS-2 acts to contractor company
        $extKsSummary = (new GetKs2Ks3SummaryQuery($sites, $ks2Acts, $ks3Certs, $contractors))
            ->execute(new GetKs2Ks3SummaryInput($assignedSite->siteId), $externalCtx);
        self::assertCount(1, $extKsSummary->ks2Acts);
        self::assertSame(122_000_00, $extKsSummary->totalKs2GrossMinor);

        $items = $estimates->listItems($this->accountId, $this->companyId, $estOut->estimateId);
        $progOut = (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
            ->execute(new SubmitWorkOrderProgressInput(
                workOrderId: $woOut->workOrderId,
                estimateItemId: $items[0]->id,
                reportedDate: '2026-11-10',
                reportedQuantityFixed6: '50.000000',
            ), $externalCtx);

        self::assertSame('submitted', $progOut->acceptanceStatus);
        self::assertSame('50.000000', $progOut->reportedQuantityFixed6);
    }

    #[Test]
    public function externalSiteListDropsAssignmentsFromAnotherCompany(): void
    {
        $conn = new ExternalIsolationConnection();
        $sites = new PgSiteRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);
        $now = new DateTimeImmutable('2026-11-05T10:00:00Z', new DateTimeZone('UTC'));
        $ownSiteId = UuidV7::generate();
        $foreignSiteId = UuidV7::generate();
        $foreignCompanyId = UuidV7::generate();

        $sites->save($this->storedSite($ownSiteId, $this->companyId, 'OWN', 11_000_00, $now));
        $sites->save($this->storedSite($foreignSiteId, $foreignCompanyId, 'FOREIGN', 99_000_00, $now));
        $contractors->save($this->storedAssignment($ownSiteId, $this->companyId, $now));
        $contractors->save($this->storedAssignment($foreignSiteId, $foreignCompanyId, $now));

        $visible = (new ListSitesQuery($sites, $contractors))->execute(
            new ListSitesInput(),
            $this->makeContext($this->externalUserId, ['app:construction_external']),
        );

        self::assertSame(1, $visible->totalCount);
        self::assertSame($ownSiteId, $visible->sites[0]['id']);
        self::assertSame('OWN', $visible->sites[0]['code']);
        self::assertNull($visible->sites[0]['internal_cost_cap_minor']);

        $contractorRead = $this->selectFor($conn, 'FROM vert_construction.cns_site_contractors');
        $siteRead = $this->selectFor($conn, 'FROM vert_construction.cns_sites');
        self::assertStringContainsString('company_id = ?', $contractorRead[0]);
        self::assertContains($this->companyId, $contractorRead[1]);
        self::assertNotContains($foreignCompanyId, $contractorRead[1]);
        self::assertStringContainsString('company_id = ?', $siteRead[0]);
        self::assertContains($this->companyId, $siteRead[1]);
        self::assertNotContains($foreignCompanyId, $siteRead[1]);
    }

    #[Test]
    public function hidesUnassignedSitesAndBlocksFlsOracleOnInternalMargin(): void
    {
        $conn = $this->createConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $ks2Acts = new PgKs2ActRepository($conn);
        $ks3Certs = new PgKs3CertificateRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-05T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;
        $runSuffix = substr(UuidV7::generate(), -8);
        $internalCtx = $this->makeContext($this->internalUserId, ['plan:base', 'app:construction']);

        $assignedSite = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-ASSIGNED-'.$runSuffix,
            name: 'Assigned Site',
            wbsPath: 'site_a',
            contractBudgetMinor: 2_000_000_00,
            internalCostCapMinor: 1_000_000_00,
        ), $internalCtx);

        $unassignedSite = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-SECRET-'.$runSuffix,
            name: 'Unassigned Secret Site',
            wbsPath: 'site_b',
            contractBudgetMinor: 12_000_000_00,
            internalCostCapMinor: 9_000_000_00,
        ), $internalCtx);

        $estAssigned = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $assignedSite->siteId,
            estimateNumber: 'LS-ASSIGNED-'.$runSuffix,
            title: 'Assigned Estimate',
            methodology: EstimateMethodology::Commercial->value,
            priceLevelQuarter: '2026-Q4',
            internalMarginMinor: 400_000_00,
            items: [
                new ImportEstimateLineInput(
                    'S1', 1, 'C-01', 'work', 'Walling', '055', 'м2', '10.000000', 1000_00, internalUnitCostMinor: 600_00
                ),
            ],
        ), $internalCtx);

        $estSecret = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $unassignedSite->siteId,
            estimateNumber: 'LS-SECRET-'.$runSuffix,
            title: 'Secret Estimate',
            methodology: EstimateMethodology::Commercial->value,
            priceLevelQuarter: '2026-Q4',
            internalMarginMinor: 2_000_000_00,
        ), $internalCtx);

        $woSecret = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            siteId: $unassignedSite->siteId,
            estimateId: $estSecret->estimateId,
            orderNumber: 'WO-SECRET-'.$runSuffix,
            title: 'Secret Work',
            assigneeUserId: $this->internalUserId,
            supervisorUserId: $this->internalUserId,
            plannedStartDate: '2026-11-01',
            plannedEndDate: '2026-11-30',
        ), $internalCtx);

        $_assign = (new AssignExternalContractorAction(
            sites: $sites,
            contractors: $contractors,
            externalSeatChecker: fn (string $acc, string $extUser): bool => $extUser === $this->externalUserId,
            resourceRoleAssigner: static function (string $acc, string $comp, string $extUser, string $presetKey, string $resRef): void {},
            clock: $clock,
        ))->execute(new AssignExternalContractorInput(
            siteId: $assignedSite->siteId,
            contractorCompanyId: $this->contractorCompanyId,
            externalUserId: $this->externalUserId,
        ), $internalCtx);

        $externalCtx = $this->makeContext($this->externalUserId, ['app:construction_external']);

        // 1. Only assigned site is visible; unassigned site is completely hidden
        $visibleSites = (new ListSitesQuery($sites, $contractors))->execute(new ListSitesInput(), $externalCtx);
        self::assertSame(1, $visibleSites->totalCount);
        self::assertSame($assignedSite->siteId, $visibleSites->sites[0]['id']);

        // 2. Submitting progress or reading dashboard/work-orders on unassigned site is denied (403 access.assigned_object_denied)
        try {
            $_ = (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
                ->execute(new SubmitWorkOrderProgressInput($woSecret->workOrderId, UuidV7::generate(), '2026-11-10', '1.000000'), $externalCtx);
            self::fail('Expected 403 access.assigned_object_denied on unassigned site.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.assigned_object_denied', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        try {
            $_ = (new GetSiteDashboardQuery($sites, $estimates, $workOrders, $ks2Acts, $contractors))
                ->execute(new GetSiteDashboardInput($unassignedSite->siteId), $externalCtx);
            self::fail('Expected 403 access.assigned_object_denied on unassigned site dashboard.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.assigned_object_denied', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // 3. Internal estimate query is denied for app:construction_external (403 entitlements.app_seat_required)
        try {
            $_ = (new GetEstimateDetailsQuery($estimates))->execute(new GetEstimateDetailsInput($estSecret->estimateId), $externalCtx);
            self::fail('Expected 403 entitlements.app_seat_required on internal estimate details.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // 4. Server-side FLS hiding + anti-oracle (403 access.fls_oracle_blocked) for BOTH app:construction_external and construction.foreman
        $foremanResolver = static fn (OperationContext $ctx): string => 'construction.foreman';
        $ptoResolver = static fn (OperationContext $ctx): string => 'construction.pto_engineer';

        $foremanSites = (new ListSitesQuery($sites, $contractors, $foremanResolver))->execute(new ListSitesInput(), $internalCtx);
        self::assertSame(2, $foremanSites->totalCount);
        self::assertNull($foremanSites->sites[0]['internal_cost_cap_minor']);

        $foremanEst = (new GetEstimateDetailsQuery($estimates, $foremanResolver))
            ->execute(new GetEstimateDetailsInput($estAssigned->estimateId), $internalCtx);
        self::assertNull($foremanEst->internalMarginMinor);
        self::assertNull($foremanEst->items[0]['internal_unit_cost_minor']);

        $foremanDash = (new GetSiteDashboardQuery($sites, $estimates, $workOrders, $ks2Acts, $contractors, $foremanResolver))
            ->execute(new GetSiteDashboardInput($assignedSite->siteId), $internalCtx);
        self::assertNull($foremanDash->internalCostCapMinor);
        self::assertSame(2_000_000_00, $foremanDash->contractBudgetMinor);

        // Fail-closed when rolePresetResolver is omitted (null) on internal seat
        $unwiredEst = (new GetEstimateDetailsQuery($estimates))
            ->execute(new GetEstimateDetailsInput($estAssigned->estimateId), $internalCtx);
        self::assertNull($unwiredEst->internalMarginMinor);
        self::assertNull($unwiredEst->items[0]['internal_unit_cost_minor']);

        // Privileged PTO engineer preset sees internal costs and margins
        $ptoEst = (new GetEstimateDetailsQuery($estimates, $ptoResolver))
            ->execute(new GetEstimateDetailsInput($estAssigned->estimateId), $internalCtx);
        self::assertSame(400_000_00, $ptoEst->internalMarginMinor);
        self::assertSame(600_00, $ptoEst->items[0]['internal_unit_cost_minor']);

        $ptoDash = (new GetSiteDashboardQuery($sites, $estimates, $workOrders, $ks2Acts, $contractors, $ptoResolver))
            ->execute(new GetSiteDashboardInput($assignedSite->siteId), $internalCtx);
        self::assertSame(1_000_000_00, $ptoDash->internalCostCapMinor);

        foreach (EstimateVolumeGuard::HIDDEN_INTERNAL_COST_FIELDS as $hiddenField) {
            foreach ([[$externalCtx, null], [$internalCtx, $foremanResolver]] as [$actorCtx, $resolver]) {
                try {
                    $_ = (new ListSitesQuery($sites, $contractors, $resolver))
                        ->execute(new ListSitesInput(filterBy: $hiddenField), $actorCtx);
                    self::fail("Expected 403 access.fls_oracle_blocked for ListSitesQuery filterBy=$hiddenField.");
                } catch (DomainProblem $problem) {
                    self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
                    self::assertSame(403, $problem->httpStatus());
                }

                try {
                    $_ = (new GetKs2Ks3SummaryQuery($sites, $ks2Acts, $ks3Certs, $contractors, $resolver))
                        ->execute(new GetKs2Ks3SummaryInput($assignedSite->siteId, sortBy: $hiddenField), $actorCtx);
                    self::fail("Expected 403 access.fls_oracle_blocked for GetKs2Ks3SummaryQuery sortBy=$hiddenField.");
                } catch (DomainProblem $problem) {
                    self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
                    self::assertSame(403, $problem->httpStatus());
                }
            }

            try {
                $_ = (new GetEstimateDetailsQuery($estimates, $foremanResolver))
                    ->execute(new GetEstimateDetailsInput($estAssigned->estimateId, filterBy: $hiddenField), $internalCtx);
                self::fail("Expected 403 access.fls_oracle_blocked for GetEstimateDetailsQuery filterBy=$hiddenField.");
            } catch (DomainProblem $problem) {
                self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }
        }
    }

    private function makeFinalKs2Act(
        string $siteId,
        string $estimateId,
        string $actNumber,
        string $counterpartyCompanyId,
        int $grossMinor,
        DateTimeImmutable $now,
    ): Ks2Act {
        $net = intdiv($grossMinor * 100, 122);
        $vat = $grossMinor - $net;

        return new Ks2Act(
            id: UuidV7::generate(),
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $siteId,
            estimateId: $estimateId,
            actNumber: $actNumber,
            revisionNo: 1,
            supersedesKs2Id: null,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyId: $counterpartyCompanyId,
            periodStart: new DateTimeImmutable('2026-11-01', new DateTimeZone('UTC')),
            periodEnd: new DateTimeImmutable('2026-11-30', new DateTimeZone('UTC')),
            actDate: new DateTimeImmutable('2026-11-30', new DateTimeZone('UTC')),
            status: KsDocumentStatus::AcceptedFinal,
            totalNetMinor: $net,
            vatRateCode: VatRateCode::Vat22,
            totalVatMinor: $vat,
            totalGrossMinor: $grossMinor,
            currency: 'RUB',
            edoFormatCode: 'fns_691_ks2',
            edoPackageId: null,
            signedXmlFileId: null,
            pdfFileId: UuidV7::generate(),
            documentJcsSha256: str_repeat('b', 64),
            financeOperationId: UuidV7::generate(),
            statutoryHoldUntil: $now->modify('+5 years'),
            createdBy: $this->internalUserId,
            finalizedBy: $this->internalUserId,
            finalizedAt: $now,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    private function createConnection(): ConnectionInterface
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return new ExternalIsolationConnection();
        }

        $adminUser = getenv('FLEXCRM_TEST_PG_ADMIN_USER') ?: 'postgres';
        $adminPass = getenv('FLEXCRM_TEST_PG_ADMIN_PASSWORD');
        $adminPassStr = is_string($adminPass) ? $adminPass : '';

        // Fail loud: propagate PDOException if FLEXCRM_TEST_PG_DSN is set and unreachable/invalid.
        $pdo = new PDO($dsn, $adminUser, $adminPassStr, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_owner') THEN
                    CREATE ROLE crm_core_owner NOLOGIN;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_runtime') THEN
                    CREATE ROLE crm_core_runtime NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_worker') THEN
                    CREATE ROLE crm_core_worker NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_core_maintenance') THEN
                    CREATE ROLE crm_core_maintenance NOLOGIN;
                END IF;
            END $$;
            CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner;
            CREATE OR REPLACE FUNCTION access.ctx_account_id() RETURNS uuid LANGUAGE sql STABLE PARALLEL SAFE
            SET search_path = pg_catalog, pg_temp AS $fn$
                SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            $fn$;
            CREATE OR REPLACE FUNCTION access.ctx_visible_company_ids() RETURNS uuid[] LANGUAGE sql STABLE PARALLEL SAFE
            SET search_path = pg_catalog, pg_temp AS $fn$
                SELECT COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[],
                    CASE
                        WHEN NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '') IS NOT NULL
                            THEN ARRAY[NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid]
                        ELSE ARRAY[]::uuid[]
                    END
                );
            $fn$;
            GRANT USAGE ON SCHEMA access TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_account_id() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_visible_company_ids() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            SQL);

        $conn = new ExternalIsolationPdoConnection($pdo, $this->accountId, $this->companyId);
        $schemaMig = require dirname(__DIR__, 2).'/migrations/vert-construction/2026_01_01_000100_create_vert_construction_schema.php';
        $rlsMig = require dirname(__DIR__, 2).'/migrations/vert-construction/2026_01_01_000200_apply_vert_construction_rls.php';
        (new ReflectionMethod($schemaMig, 'upTenant'))->invoke($schemaMig, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));
        (new ReflectionMethod($rlsMig, 'upTenant'))->invoke($rlsMig, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));

        return $conn;
    }

    private function storedSite(string $id, string $companyId, string $code, int $internalCostCapMinor, DateTimeImmutable $now): ConstructionSite
    {
        return new ConstructionSite(
            id: $id,
            accountId: $this->accountId,
            companyId: $companyId,
            parentSiteId: null,
            wbsPath: SiteWbsPath::fromString(strtolower($code)),
            code: $code,
            name: $code.' site',
            siteKind: 'project_site',
            status: 'active',
            addressText: null,
            cadastralNumber: null,
            customerCompanyId: null,
            dealId: null,
            projectSpaceId: null,
            contractBudgetMinor: 1_000_00,
            internalCostCapMinor: $internalCostCapMinor,
            currency: 'RUB',
            plannedStartDate: null,
            plannedEndDate: null,
            ownerUserId: $this->internalUserId,
            departmentId: null,
            deptPath: null,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    private function storedAssignment(string $siteId, string $companyId, DateTimeImmutable $now): SiteContractorAssignment
    {
        return new SiteContractorAssignment(
            id: UuidV7::generate(),
            accountId: $this->accountId,
            companyId: $companyId,
            siteId: $siteId,
            contractorCompanyId: $this->contractorCompanyId,
            externalUserId: $this->externalUserId,
            contractorRoleKind: ContractorRoleKind::Subcontractor,
            allowedWbsSubtree: null,
            status: 'active',
            assignedBy: $this->internalUserId,
            assignedAt: $now,
        );
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function selectFor(ExternalIsolationConnection $conn, string $needle): array
    {
        foreach ($conn->selects as [$sql, $bindings]) {
            if (str_contains($sql, $needle)) {
                return [$sql, $bindings];
            }
        }

        self::fail('Expected a select containing '.$needle);

        return ['', []];
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(string $userId, array $slots): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($this->accountId),
            activeCompanyId: SdkUuidV7::fromString($this->companyId),
            companyMode: 'company',
            visibleCompanyIds: [$this->companyId],
            actorUserId: SdkUuidV7::fromString($userId),
            activeRoleId: SdkUuidV7::fromString($this->roleId),
            orgScopeLtree: 'root',
            licensedAppSlots: $slots,
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 10_000_000_000,
            channel: 'in_process',
        );
    }
}

final class ExternalIsolationConnection implements ConnectionInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $sites = [];
    /** @var array<string, array<string, mixed>> */
    private array $estimates = [];
    /** @var array<string, array<string, mixed>> */
    private array $estimateItems = [];
    /** @var array<string, array<string, mixed>> */
    private array $workOrders = [];
    /** @var array<string, array<string, mixed>> */
    private array $progress = [];
    /** @var array<string, array<string, mixed>> */
    private array $ks2Acts = [];
    /** @var array<string, array<string, mixed>> */
    private array $ks3Certs = [];
    /** @var array<string, array<string, mixed>> */
    private array $contractors = [];
    /** @var list<array{0: string, 1: list<mixed>}> */
    public array $selects = [];

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return $this->select($query, $bindings, $useReadPdo)[0] ?? null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $sql = (string) $query;
        $this->selects[] = [$sql, $bindings];

        if (str_contains($sql, 'FROM vert_construction.cns_sites')) {
            if (str_contains($sql, 'AND id = ?')) {
                $id = (string) ($bindings[2] ?? '');
                $row = $this->sites[$id] ?? null;
                if ($row === null || (string) $row['company_id'] !== (string) ($bindings[1] ?? '')) {
                    return [];
                }

                return [(object) $row];
            }
            if (str_contains($sql, 'AND id IN')) {
                $companyId = (string) ($bindings[1] ?? '');
                $out = [];
                foreach (array_slice($bindings, 2) as $id) {
                    $row = $this->sites[(string) $id] ?? null;
                    if ($row !== null && (string) $row['company_id'] === $companyId) {
                        $out[] = (object) $row;
                    }
                }
                return $out;
            }
            $companyId = (string) ($bindings[1] ?? '');
            $out = [];
            foreach ($this->sites as $row) {
                if ((string) $row['company_id'] === $companyId) {
                    $out[] = (object) $row;
                }
            }

            return $out;
        }

        if (str_contains($sql, 'FROM vert_construction.cns_site_contractors')) {
            if (str_contains($sql, 'AND site_id = ? AND external_user_id = ?')) {
                $key = $bindings[0].'|'.$bindings[2].'|'.$bindings[3];
                $row = $this->contractors[$key] ?? null;
                if ($row === null || (string) $row['company_id'] !== (string) ($bindings[1] ?? '')) {
                    return [];
                }

                return [(object) $row];
            }
            if (str_contains($sql, 'WHERE account_id = ? AND company_id = ? AND external_user_id = ?')) {
                $acc = (string) ($bindings[0] ?? '');
                $companyId = (string) ($bindings[1] ?? '');
                $usr = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->contractors as $row) {
                    if ($row['account_id'] === $acc && (string) $row['company_id'] === $companyId && $row['external_user_id'] === $usr && $row['status'] === 'active') {
                        $out[] = (object) $row;
                    }
                }
                return $out;
            }
        }

        if (str_contains($sql, 'FROM vert_construction.cns_estimates')) {
            if (str_contains($sql, 'AND site_id = ?')) {
                $siteId = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->estimates as $est) {
                    if ($est['site_id'] === $siteId) {
                        $out[] = (object) $est;
                    }
                }
                return $out;
            }
            $id = (string) ($bindings[2] ?? '');
            return isset($this->estimates[$id]) ? [(object) $this->estimates[$id]] : [];
        }

        if (str_contains($sql, 'FROM vert_construction.cns_estimate_items')) {
            $estId = (string) ($bindings[2] ?? '');
            $out = [];
            foreach ($this->estimateItems as $item) {
                if ($item['estimate_id'] === $estId) {
                    $out[] = (object) $item;
                }
            }
            return $out;
        }

        if (str_contains($sql, 'FROM vert_construction.cns_work_orders')) {
            if (str_contains($sql, 'AND site_id = ?')) {
                $siteId = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->workOrders as $wo) {
                    if ($wo['site_id'] === $siteId) {
                        $out[] = (object) $wo;
                    }
                }
                return $out;
            }
            $id = (string) ($bindings[2] ?? '');
            return isset($this->workOrders[$id]) ? [(object) $this->workOrders[$id]] : [];
        }

        if (str_contains($sql, 'FROM vert_construction.cns_ks2_acts')) {
            if (str_contains($sql, 'AND site_id = ?')) {
                $siteId = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->ks2Acts as $act) {
                    if ($act['site_id'] === $siteId) {
                        $out[] = (object) $act;
                    }
                }
                return $out;
            }
            $id = (string) ($bindings[2] ?? '');
            return isset($this->ks2Acts[$id]) ? [(object) $this->ks2Acts[$id]] : [];
        }

        if (str_contains($sql, 'FROM vert_construction.cns_ks3_certificates')) {
            if (str_contains($sql, 'AND site_id = ?')) {
                $siteId = (string) ($bindings[2] ?? '');
                $out = [];
                foreach ($this->ks3Certs as $cert) {
                    if ($cert['site_id'] === $siteId) {
                        $out[] = (object) $cert;
                    }
                }
                return $out;
            }
        }

        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return $this->statement($query, $bindings); }
    public function update($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }
    public function delete($query, $bindings = []): int { return 0; }

    public function statement($query, $bindings = []): bool
    {
        $sql = (string) $query;

        if (str_contains($sql, 'INSERT INTO vert_construction.cns_sites')) {
            $this->sites[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'parent_site_id' => $bindings[3], 'wbs_path' => $bindings[4], 'code' => $bindings[5],
                'name' => $bindings[6], 'site_kind' => $bindings[7], 'status' => $bindings[8],
                'address_text' => $bindings[9], 'cadastral_number' => $bindings[10],
                'customer_company_id' => $bindings[11], 'deal_id' => $bindings[12],
                'project_space_id' => $bindings[13], 'contract_budget_minor' => $bindings[14],
                'internal_cost_cap_minor' => $bindings[15], 'currency' => $bindings[16],
                'planned_start_date' => $bindings[17], 'planned_end_date' => $bindings[18],
                'owner_user_id' => $bindings[19], 'department_id' => $bindings[20],
                'dept_path' => $bindings[21], 'created_at' => $bindings[22], 'updated_at' => $bindings[23],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_estimates')) {
            $this->estimates[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'estimate_number' => $bindings[4], 'revision_no' => $bindings[5],
                'title' => $bindings[6], 'methodology' => $bindings[7], 'price_level_quarter' => $bindings[8],
                'status' => $bindings[9], 'validation_421pr_status' => $bindings[10],
                'validation_report_json' => $bindings[11], 'validated_at' => $bindings[12],
                'source_file_id' => $bindings[13], 'total_direct_cost_minor' => $bindings[14],
                'total_overhead_minor' => $bindings[15], 'total_estimated_profit_minor' => $bindings[16],
                'total_net_minor' => $bindings[17], 'vat_rate_code' => $bindings[18],
                'total_vat_minor' => $bindings[19], 'total_gross_minor' => $bindings[20],
                'internal_margin_minor' => $bindings[21], 'currency' => $bindings[22],
                'created_by' => $bindings[23], 'approved_by' => $bindings[24], 'approved_at' => $bindings[25],
                'created_at' => $bindings[26], 'updated_at' => $bindings[27],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_estimate_items')) {
            $this->estimateItems[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'estimate_id' => $bindings[3], 'section_code' => $bindings[4], 'line_no' => $bindings[5],
                'normative_code' => $bindings[6], 'item_kind' => $bindings[7], 'name' => $bindings[8],
                'okei_unit_code' => $bindings[9], 'unit_label' => $bindings[10], 'quantity' => $bindings[11],
                'unit_price_net_minor' => $bindings[12], 'overhead_bps' => $bindings[13],
                'profit_bps' => $bindings[14], 'line_net_minor' => $bindings[15],
                'internal_unit_cost_minor' => $bindings[16], 'closed_quantity_cumul' => $bindings[17],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_work_orders')) {
            $this->workOrders[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'estimate_id' => $bindings[4], 'order_number' => $bindings[5],
                'title' => $bindings[6], 'status' => $bindings[7], 'contractor_company_id' => $bindings[8],
                'assignee_user_id' => $bindings[9], 'supervisor_user_id' => $bindings[10],
                'planned_start_date' => $bindings[11], 'planned_end_date' => $bindings[12],
                'planned_amount_minor' => $bindings[13], 'created_at' => $bindings[14], 'updated_at' => $bindings[15],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_work_order_progress')) {
            $rawUuidArr = trim((string) $bindings[10], '{}');
            $files = $rawUuidArr === '' ? [] : explode(',', $rawUuidArr);
            $this->progress[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'work_order_id' => $bindings[4], 'estimate_item_id' => $bindings[5],
                'reported_date' => $bindings[6], 'reported_quantity' => $bindings[7],
                'accepted_quantity' => $bindings[8], 'acceptance_status' => $bindings[9],
                'evidence_file_ids_json' => json_encode($files, JSON_THROW_ON_ERROR),
                'submitted_by' => $bindings[11], 'reviewed_by' => $bindings[12], 'reviewed_at' => $bindings[13],
                'review_comment' => $bindings[14], 'included_in_ks2_id' => $bindings[15], 'created_at' => $bindings[16],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_ks2_acts')) {
            $this->ks2Acts[(string) $bindings[0]] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'estimate_id' => $bindings[4], 'act_number' => $bindings[5],
                'revision_no' => $bindings[6], 'supersedes_ks2_id' => $bindings[7],
                'accounting_direction' => $bindings[8], 'counterparty_company_id' => $bindings[9],
                'period_start' => $bindings[10], 'period_end' => $bindings[11], 'act_date' => $bindings[12],
                'status' => $bindings[13], 'total_net_minor' => $bindings[14], 'vat_rate_code' => $bindings[15],
                'total_vat_minor' => $bindings[16], 'total_gross_minor' => $bindings[17],
                'currency' => $bindings[18], 'edo_format_code' => $bindings[19], 'edo_package_id' => $bindings[20],
                'signed_xml_file_id' => $bindings[21], 'pdf_file_id' => $bindings[22],
                'document_jcs_sha256' => $bindings[23], 'finance_operation_id' => $bindings[24],
                'statutory_hold_until' => $bindings[25], 'created_by' => $bindings[26],
                'finalized_by' => $bindings[27], 'finalized_at' => $bindings[28],
                'created_at' => $bindings[29], 'updated_at' => $bindings[30],
            ];
        } elseif (str_contains($sql, 'INSERT INTO vert_construction.cns_site_contractors')) {
            $key = $bindings[1].'|'.$bindings[3].'|'.$bindings[5];
            $this->contractors[$key] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'site_id' => $bindings[3], 'contractor_company_id' => $bindings[4],
                'external_user_id' => $bindings[5], 'contractor_role_kind' => $bindings[6],
                'allowed_wbs_subtree' => $bindings[7], 'status' => $bindings[8],
                'assigned_by' => $bindings[9], 'assigned_at' => $bindings[10], 'revoked_at' => $bindings[11],
            ];
        }

        return true;
    }

    public function affectingStatement($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }
    public function unprepared($query): bool { return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack($toLevel = null): void {}
    public function transactionLevel(): int { return 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_e92'; }
}

final class ExternalIsolationPdoConnection implements ConnectionInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $accountId,
        private readonly string $companyId,
    ) {}

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return $this->select($query, $bindings, $useReadPdo)[0] ?? null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed
    {
        $stmt = $this->pdo->prepare((string) $query);
        $stmt->execute($this->prepareBindings($bindings));

        return $stmt->fetchColumn();
    }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $stmt = $this->pdo->prepare((string) $query);
        $stmt->execute($this->prepareBindings($bindings));

        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator
    {
        foreach ($this->select($query, $bindings, $useReadPdo) as $row) {
            yield $row;
        }
    }
    public function insert($query, $bindings = []): bool { return $this->statement($query, $bindings); }
    public function update($query, $bindings = []): int { return $this->affectingStatement($query, $bindings); }
    public function delete($query, $bindings = []): int { return $this->affectingStatement($query, $bindings); }
    public function statement($query, $bindings = []): bool
    {
        $stmt = $this->pdo->prepare((string) $query);

        return $stmt->execute($this->prepareBindings($bindings));
    }
    public function affectingStatement($query, $bindings = []): int
    {
        $stmt = $this->pdo->prepare((string) $query);
        $stmt->execute($this->prepareBindings($bindings));

        return $stmt->rowCount();
    }
    public function unprepared($query): bool { $this->pdo->exec((string) $query); return true; }
    public function prepareBindings(array $bindings): array
    {
        return array_map(static fn (mixed $v): mixed => is_bool($v) ? ($v ? 'true' : 'false') : $v, $bindings);
    }
    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        $own = ! $this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
            $this->applySessionGucs();
        }
        try {
            $res = $callback($this);
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $res;
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
        $this->applySessionGucs();
    }
    public function commit(): void { $this->pdo->commit(); }
    public function rollBack($toLevel = null): void { $this->pdo->rollBack(); }
    public function transactionLevel(): int { return $this->pdo->inTransaction() ? 1 : 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return (string) $this->pdo->query('SELECT current_database()')->fetchColumn(); }

    private function applySessionGucs(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                    pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                    pg_catalog.set_config('flexcrm.company_id', ?, true),
                    pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                    pg_catalog.set_config('flexcrm.read_verticals', 'construction', true),
                    pg_catalog.set_config('flexcrm.write_verticals', 'construction', true)"
        );
        if ($stmt !== false) {
            $stmt->execute([$this->accountId, $this->companyId, $this->companyId, '{'.$this->companyId.'}']);
        }
    }
}
