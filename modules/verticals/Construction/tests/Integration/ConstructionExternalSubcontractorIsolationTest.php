<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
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
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesInput;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesQuery;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\EstimateMethodology;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgEstimateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgKs2ActRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgKs3CertificateRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgSiteContractorRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgSiteRepository;
use FlexCrm\Verticals\Construction\Infrastructure\Persistence\PgWorkOrderRepository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
    '/modules/verticals/Construction/src/Application/Queries/GetEstimateDetailsQuery.php',
    '/modules/verticals/Construction/src/Application/Queries/GetKs2Ks3SummaryQuery.php',
] as $relFile) {
    require_once $repoRoot.$relFile;
}

final class ConstructionExternalSubcontractorIsolationTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0902-7000-8000-000000002001';
    private const string COMPANY_ID = '0194f3a0-0902-7000-8000-000000002002';
    private const string INTERNAL_USER_ID = '0194f3a0-0902-7000-8000-000000002003';
    private const string EXTERNAL_USER_ID = '0194f3a0-0902-7000-8000-000000002004';
    private const string CONTRACTOR_COMPANY_ID = '0194f3a0-0902-7000-8000-000000002005';
    private const string ROLE_ID = '0194f3a0-0902-7000-8000-000000002006';

    #[Test]
    public function allowsStandaloneExternalSeatToReportProgressOnAssignedSiteOnly(): void
    {
        $conn = new ExternalIsolationConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-05T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;

        $internalCtx = $this->makeContext(self::INTERNAL_USER_ID, ['plan:base', 'app:construction']);
        $assignedSite = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-EXT-1',
            name: 'Assigned Tower',
            wbsPath: 'tower_1.sec_a',
            contractBudgetMinor: 5_000_000_00,
            internalCostCapMinor: 3_500_000_00,
        ), $internalCtx);

        $estOut = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $assignedSite->siteId,
            estimateNumber: 'LS-EXT-01',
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
            orderNumber: 'WO-EXT-01',
            title: 'Cladding Section A',
            assigneeUserId: self::EXTERNAL_USER_ID,
            supervisorUserId: self::INTERNAL_USER_ID,
            plannedStartDate: '2026-11-01',
            plannedEndDate: '2026-11-30',
            plannedAmountMinor: 500_000_00,
            contractorCompanyId: self::CONTRACTOR_COMPANY_ID,
        ), $internalCtx);

        /** @var list<array<string, string>> $assignedRoles */
        $assignedRoles = [];
        $assignOut = (new AssignExternalContractorAction(
            sites: $sites,
            contractors: $contractors,
            externalSeatChecker: static fn (string $acc, string $extUser): bool => $extUser === self::EXTERNAL_USER_ID,
            resourceRoleAssigner: static function (string $acc, string $comp, string $extUser, string $presetKey, string $resRef) use (&$assignedRoles): void {
                $assignedRoles[] = [
                    'user' => $extUser,
                    'preset' => $presetKey,
                    'resource_ref' => $resRef,
                ];
            },
            clock: $clock,
        ))->execute(new AssignExternalContractorInput(
            siteId: $assignedSite->siteId,
            contractorCompanyId: self::CONTRACTOR_COMPANY_ID,
            externalUserId: self::EXTERNAL_USER_ID,
            contractorRoleKind: 'subcontractor',
            allowedWbsSubtree: 'tower_1.sec_a',
        ), $internalCtx);

        self::assertSame('construction.subcontractor_foreman', $assignOut->presetRoleKey);
        self::assertSame('construction.site:'.$assignedSite->siteId, $assignOut->resourceRef);
        self::assertCount(1, $assignedRoles);

        // External user holds ONLY app:construction_external (NO plan:base!)
        $externalCtx = $this->makeContext(self::EXTERNAL_USER_ID, ['app:construction_external']);

        $visibleSites = (new ListSitesQuery($sites, $contractors))->execute(new ListSitesInput(), $externalCtx);
        self::assertSame(1, $visibleSites->totalCount);
        self::assertSame($assignedSite->siteId, $visibleSites->sites[0]['id']);
        self::assertNull($visibleSites->sites[0]['internal_cost_cap_minor'], 'FLS Hidden must redact internal_cost_cap_minor.');

        $items = $estimates->listItems(self::ACCOUNT_ID, self::COMPANY_ID, $estOut->estimateId);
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
    public function hidesUnassignedSitesAndBlocksFlsOracleOnInternalMargin(): void
    {
        $conn = new ExternalIsolationConnection();
        $sites = new PgSiteRepository($conn);
        $estimates = new PgEstimateRepository($conn);
        $workOrders = new PgWorkOrderRepository($conn);
        $ks2Acts = new PgKs2ActRepository($conn);
        $ks3Certs = new PgKs3CertificateRepository($conn);
        $contractors = new PgSiteContractorRepository($conn);

        $now = new DateTimeImmutable('2026-11-05T10:00:00Z', new DateTimeZone('UTC'));
        $clock = static fn (): DateTimeImmutable => $now;
        $internalCtx = $this->makeContext(self::INTERNAL_USER_ID, ['plan:base', 'app:construction']);

        $assignedSite = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-ASSIGNED',
            name: 'Assigned Site',
            wbsPath: 'site_a',
            internalCostCapMinor: 1_000_000_00,
        ), $internalCtx);

        $unassignedSite = (new CreateSiteAction($sites, clock: $clock))->execute(new CreateSiteInput(
            code: 'SITE-SECRET',
            name: 'Unassigned Secret Site',
            wbsPath: 'site_b',
            internalCostCapMinor: 9_000_000_00,
        ), $internalCtx);

        $estOut = (new ImportEstimateAction($sites, $estimates, clock: $clock))->execute(new ImportEstimateInput(
            siteId: $unassignedSite->siteId,
            estimateNumber: 'LS-SECRET',
            title: 'Secret Estimate',
            methodology: EstimateMethodology::Commercial->value,
            priceLevelQuarter: '2026-Q4',
            internalMarginMinor: 2_000_000_00,
        ), $internalCtx);

        $woSecret = (new CreateWorkOrderAction($sites, $estimates, $workOrders, clock: $clock))->execute(new CreateWorkOrderInput(
            siteId: $unassignedSite->siteId,
            estimateId: $estOut->estimateId,
            orderNumber: 'WO-SECRET',
            title: 'Secret Work',
            assigneeUserId: self::INTERNAL_USER_ID,
            supervisorUserId: self::INTERNAL_USER_ID,
            plannedStartDate: '2026-11-01',
            plannedEndDate: '2026-11-30',
        ), $internalCtx);

        (new AssignExternalContractorAction($sites, $contractors, clock: $clock))
            ->execute(new AssignExternalContractorInput(
                siteId: $assignedSite->siteId,
                contractorCompanyId: self::CONTRACTOR_COMPANY_ID,
                externalUserId: self::EXTERNAL_USER_ID,
            ), $internalCtx);

        $externalCtx = $this->makeContext(self::EXTERNAL_USER_ID, ['app:construction_external']);

        // 1. Only assigned site is visible; unassigned site is completely hidden
        $visibleSites = (new ListSitesQuery($sites, $contractors))->execute(new ListSitesInput(), $externalCtx);
        self::assertSame(1, $visibleSites->totalCount);
        self::assertSame($assignedSite->siteId, $visibleSites->sites[0]['id']);

        // 2. Submitting progress on unassigned site work order is denied (403 access.assigned_object_denied)
        try {
            (new SubmitWorkOrderProgressAction($workOrders, $sites, $estimates, $contractors, clock: $clock))
                ->execute(new SubmitWorkOrderProgressInput($woSecret->workOrderId, UuidV7::generate(), '2026-11-10', '1.000000'), $externalCtx);
            self::fail('Expected 403 access.assigned_object_denied on unassigned site.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.assigned_object_denied', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // 3. Internal estimate query is denied for app:construction_external (403 entitlements.app_seat_required)
        try {
            (new GetEstimateDetailsQuery($estimates))->execute(new GetEstimateDetailsInput($estOut->estimateId), $externalCtx);
            self::fail('Expected 403 entitlements.app_seat_required on internal estimate details.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.app_seat_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        // 4. Anti-oracle: filtering/sorting by FLS-hidden fields returns 403 access.fls_oracle_blocked
        foreach (['internal_cost_cap_minor', 'internal_margin_minor', 'internal_unit_cost_minor'] as $hiddenField) {
            try {
                (new ListSitesQuery($sites, $contractors))->execute(new ListSitesInput(filterBy: $hiddenField), $externalCtx);
                self::fail("Expected 403 access.fls_oracle_blocked for filterBy=$hiddenField.");
            } catch (DomainProblem $problem) {
                self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }

            try {
                (new GetKs2Ks3SummaryQuery($sites, $ks2Acts, $ks3Certs, $contractors))
                    ->execute(new GetKs2Ks3SummaryInput($assignedSite->siteId, sortBy: $hiddenField), $externalCtx);
                self::fail("Expected 403 access.fls_oracle_blocked for sortBy=$hiddenField.");
            } catch (DomainProblem $problem) {
                self::assertSame('access.fls_oracle_blocked', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }
        }
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(string $userId, array $slots): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: SdkUuidV7::fromString($userId),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_ID),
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
    private array $contractors = [];

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return $this->select($query, $bindings, $useReadPdo)[0] ?? null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }

    public function select($query, $bindings = [], $useReadPdo = true): array
    {
        $sql = (string) $query;

        if (str_contains($sql, 'FROM vert_construction.cns_sites')) {
            if (str_contains($sql, 'AND id = ?')) {
                $id = (string) ($bindings[2] ?? '');
                return isset($this->sites[$id]) ? [(object) $this->sites[$id]] : [];
            }
            if (str_contains($sql, 'AND id IN')) {
                $ids = array_slice($bindings, 1);
                $out = [];
                foreach ($ids as $id) {
                    if (isset($this->sites[(string) $id])) {
                        $out[] = (object) $this->sites[(string) $id];
                    }
                }
                return $out;
            }
            return array_values(array_map(static fn (array $r): object => (object) $r, $this->sites));
        }

        if (str_contains($sql, 'FROM vert_construction.cns_site_contractors')) {
            if (str_contains($sql, 'AND site_id = ? AND external_user_id = ?')) {
                $key = $bindings[0].'|'.$bindings[1].'|'.$bindings[2];
                return isset($this->contractors[$key]) ? [(object) $this->contractors[$key]] : [];
            }
            if (str_contains($sql, 'WHERE account_id = ? AND external_user_id = ?')) {
                $acc = (string) ($bindings[0] ?? '');
                $usr = (string) ($bindings[1] ?? '');
                $out = [];
                foreach ($this->contractors as $row) {
                    if ($row['account_id'] === $acc && $row['external_user_id'] === $usr && $row['status'] === 'active') {
                        $out[] = (object) $row;
                    }
                }
                return $out;
            }
        }

        if (str_contains($sql, 'FROM vert_construction.cns_estimates')) {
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
            $id = (string) ($bindings[2] ?? '');
            return isset($this->workOrders[$id]) ? [(object) $this->workOrders[$id]] : [];
        }

        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true): \Generator { yield from []; }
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
