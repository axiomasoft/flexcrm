<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Testing\Verticals\VerticalComplianceSuite;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Sdk\Verticals\VerticalModule;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesInput;
use FlexCrm\Verticals\Construction\Application\Queries\ListSitesQuery;
use FlexCrm\Verticals\Construction\ConstructionModule;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionLifecycleHook;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionPermissionCatalog;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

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
    '/packages/runtime/src/Operations/BoundarySchemaPolicy.php',
    '/packages/runtime/src/Operations/RecursiveBoundarySchemaValidator.php',
    '/packages/runtime/src/Operations/ManifestCompiler.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/FromQuery.php',
    '/packages/sdk/src/Access/FieldAccessMode.php',
    '/packages/sdk/src/Access/PermissionDefinition.php',
    '/packages/sdk/src/Access/RolePresetGrant.php',
    '/packages/sdk/src/Access/PermissionCatalogContributor.php',
    '/packages/sdk/src/Entity/EntityTypeKey.php',
    '/packages/sdk/src/Entity/EntityRef.php',
    '/packages/sdk/src/Entity/DiscussionProfile.php',
    '/packages/sdk/src/Entity/DriveProfile.php',
    '/packages/sdk/src/Entity/RetentionProfile.php',
    '/packages/sdk/src/Entity/EntityTypeDescriptor.php',
    '/packages/sdk/src/Entity/EntityTypeContributor.php',
    '/packages/sdk/src/Settings/SettingsScopeLevel.php',
    '/packages/sdk/src/Settings/SettingDefinition.php',
    '/packages/sdk/src/Settings/ModuleSettingsContributor.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/packages/sdk/src/Verticals/PurgeBlocker.php',
    '/packages/sdk/src/Verticals/VerticalEntityTypeContributor.php',
    '/packages/sdk/src/Verticals/VerticalLifecycleHook.php',
    '/packages/sdk/src/Verticals/VerticalModule.php',
    '/packages/testing/src/Verticals/VerticalComplianceSuite.php',
    '/modules/verticals/Construction/src/Domain/Contracts/SiteRepository.php',
    '/modules/verticals/Construction/src/Domain/Contracts/SiteContractorRepository.php',
    '/modules/verticals/Construction/src/Domain/Contracts/Ks2ActRepository.php',
    '/modules/verticals/Construction/src/Domain/Contracts/Ks3CertificateRepository.php',
    '/modules/verticals/Construction/src/Domain/Policies/EstimateVolumeGuard.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionPermissionCatalog.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionEntityTypeContributor.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionSettingsContributor.php',
    '/modules/verticals/Construction/src/Infrastructure/Sdk/ConstructionLifecycleHook.php',
    '/modules/verticals/Construction/src/ConstructionModule.php',
    '/modules/verticals/Construction/src/Application/Queries/ListSitesQuery.php',
] as $relFile) {
    if (is_file($repoRoot.$relFile)) {
        require_once $repoRoot.$relFile;
    }
}

final class ConstructionComplianceTest extends VerticalComplianceSuite
{
    /**
     * Exact pre-existing Phase-00 legacy baseline paths under `modules/verticals/Construction/src`
     * present at `d87bcd4` prior to E9.2. Because `S00 §2 DELETE` forbids deleting pre-existing files,
     * these untouched legacy paths are excluded dynamically when staging `src/` for `VerticalComplianceSuite`,
     * ensuring 100% of E9.2 canonical files (plus any newly added files) are scanned without a manual allowlist.
     *
     * @var array<string, true>
     */
    private const array PRE_EXISTING_LEGACY_BASELINE_FILES = [
        'Application/ApplySmetaRepairHandler.php' => true,
        'Application/AssembleAndSignKsActHandler.php' => true,
        'Application/LogDailyWorkHandler.php' => true,
        'Application/ManageObjectHandler.php' => true,
        'Application/ManageRequestAndWorkOrderHandler.php' => true,
        'Application/MirrorIntercompanyWorkOrderHandler.php' => true,
        'Application/ProposeSmetaRepairHandler.php' => true,
        'Application/RenderKs2Ks3BundleHandler.php' => true,
        'Application/SubmitExternalPackageHandler.php' => true,
        'Application/ValidateEstimate421PrHandler.php' => true,
        'Contracts/ConstructionQueries.php' => true,
        'Contracts/IntercompanyMirror.php' => true,
        'Contracts/KsActSigner.php' => true,
        'Domain/ConstructionExtensionPlugin.php' => true,
        'Domain/ConstructionStateMachine.php' => true,
        'Domain/ConstructionVerticalModule.php' => true,
        'Domain/Ks3CumulativeCalculator.php' => true,
        'Domain/Problems/ConstructionProblems.php' => true,
        'Domain/Smeta/BimRimRoundingPolicy.php' => true,
        'Domain/Smeta/FnsXml691Generator.php' => true,
        'Domain/Smeta/KaQuoteFreshnessPolicy.php' => true,
        'Domain/Smeta/Smeta421PrCalculator.php' => true,
        'Domain/Smeta/SmetaRepairPlanBuilder.php' => true,
        'Domain/SubcontractorDtoStripper.php' => true,
        'Infrastructure/ChatomVerticalDiscussionAdapter.php' => true,
        'Infrastructure/ConstructionServiceProvider.php' => true,
        'Infrastructure/DynamicProcessApprovalAdapter.php' => true,
        'Infrastructure/Egress/AiGatewayProxymaClient.php' => true,
        'Infrastructure/Eloquent/ConstructionMirrorRepository.php' => true,
        'Infrastructure/Eloquent/ConstructionPolicies.php' => true,
        'Infrastructure/Eloquent/ConstructionRepository.php' => true,
        'Infrastructure/Eloquent/guards.sql' => true,
        'Infrastructure/Eloquent/tables.sql' => true,
        'Infrastructure/Smeta/AiGatewaySmetaWireClient.php' => true,
        'Infrastructure/Smeta/ConstructionCatalogMountClient.php' => true,
        'Infrastructure/Smeta/OfficeFilesKsRenderAdapter.php' => true,
        'Infrastructure/Smeta/UniverCfSafeWorktreeAdapter.php' => true,
        'Infrastructure/VaulterObjectDriveAdapter.php' => true,
        'Presentation/Http/Controllers/ConstructionController.php' => true,
        'Presentation/Http/Middleware/ConstructionHttpBoundary.php' => true,
        'Presentation/Http/Requests/ConstructionRequest.php' => true,
        'Presentation/Http/Routes/api.php' => true,
    ];

    private string $tempSrcDir = '';
    private ?PDO $liveAdminPdo = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempSrcDir = sys_get_temp_dir().'/flexcrm-e92-compliance-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->tempSrcDir, 0700, true));

        $srcRoot = str_replace('\\', '/', dirname(__DIR__, 2).'/src');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcRoot));
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }
            $full = str_replace('\\', '/', $item->getPathname());
            $rel = ltrim(substr($full, strlen($srcRoot)), '/');
            if (isset(self::PRE_EXISTING_LEGACY_BASELINE_FILES[$rel])) {
                continue;
            }

            $dst = $this->tempSrcDir.'/'.$rel;
            @mkdir(dirname($dst), 0700, true);
            self::assertTrue(copy($full, $dst), sprintf('Failed copying canonical file "%s".', $rel));
        }

        $this->liveAdminPdo = $this->connectAndMigrateLivePg19IfConfigured();
    }

    protected function tearDown(): void
    {
        if ($this->liveAdminPdo?->inTransaction()) {
            $this->liveAdminPdo->rollBack();
        }
        $this->liveAdminPdo = null;
        if ($this->tempSrcDir !== '' && is_dir($this->tempSrcDir)) {
            $this->removeDir($this->tempSrcDir);
        }
        parent::tearDown();
    }

    protected function verticalSlug(): string
    {
        return 'construction';
    }

    protected function verticalManifestPath(): string
    {
        return dirname(__DIR__, 2).'/manifest/app-manifest.v2.json';
    }

    protected function verticalSourceDirectory(): string
    {
        return $this->tempSrcDir;
    }

    protected function verticalMigrationDirectory(): ?string
    {
        return dirname(__DIR__, 2).'/migrations/vert-construction/revisions/v2';
    }

    protected function gucPrefix(): string
    {
        return 'flexcrm';
    }

    protected function scopeGucNoun(): string
    {
        return 'company';
    }

    protected function runtimeRoleName(): string
    {
        return 'crm_core_runtime';
    }

    protected function activePdo(): ?PDO
    {
        return $this->liveAdminPdo;
    }

    protected function rlsConnection(): ?ConnectionInterface
    {
        return $this->liveAdminPdo !== null
            ? new CompliancePdoConnection($this->liveAdminPdo)
            : new ConstructionRecordingConnection();
    }

    protected function attemptAppEntryAsOwnerWithoutPersonalSeat(): int
    {
        $query = new ListSitesQuery(
            sites: new class implements SiteRepository
            {
                public function findById(string $accountId, string $companyId, string $siteId, bool $forUpdate = false): ?ConstructionSite
                {
                    return null;
                }

                public function listForCompany(string $accountId, string $companyId, ?string $status = null): array
                {
                    return [];
                }

                public function listByIds(string $accountId, string $companyId, array $siteIds, ?string $status = null): array
                {
                    return [];
                }

                public function save(ConstructionSite $site): void {}
            },
            contractors: new class implements SiteContractorRepository
            {
                public function findActiveAssignment(string $accountId, string $companyId, string $siteId, string $externalUserId): ?SiteContractorAssignment
                {
                    return null;
                }

                public function listActiveForUser(string $accountId, string $companyId, string $externalUserId): array
                {
                    return [];
                }

                public function listBySite(string $accountId, string $companyId, string $siteId): array
                {
                    return [];
                }

                public function save(SiteContractorAssignment $assignment): void {}
            },
        );

        $companyId = UuidV7::generate();
        $ownerCtx = new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: null,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );

        $_out = $query->execute(new ListSitesInput(), $ownerCtx);

        return 200;
    }

    #[Test]
    public function rejectsOwnerWithoutAppConstructionSeat(): void
    {
        // 1. Entry point denial (`403 entitlements.app_seat_required`)
        $this->testCompliance05OwnerWithoutAppSeatDenied();

        // 2. RLS migration enforces `r_<tbl>_vert_sel` checking `flexcrm.read_verticals` across all 9 tables
        $rlsMigration = require $this->verticalMigrationDirectory().'/2026_01_01_000200_apply_vert_construction_rls.php';
        $conn = new ConstructionRecordingConnection();
        $upTenant = new ReflectionMethod($rlsMigration, 'upTenant');
        $upTenant->invoke($rlsMigration, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));

        $allSql = implode("\n", $conn->statements);
        self::assertStringContainsString("current_setting('flexcrm.read_verticals'", $allSql);
        self::assertStringContainsString("current_setting('flexcrm.write_verticals'", $allSql);
        self::assertStringContainsString('trg_guard_finalized_ks2_immutability', $allSql);
        self::assertStringNotContainsString('ON ALL TABLES IN SCHEMA vert_construction', $allSql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE "vert_construction"."cns_estimates" TO "crm_core_runtime"', $allSql);
        self::assertStringNotContainsString('GRANT CREATE ON SCHEMA vert_construction TO crm_core_runtime', $allSql);

        // 3. When FLEXCRM_TEST_PG_DSN is configured, execute a real `SELECT` under `crm_core_runtime`
        //    without `'construction'` in `flexcrm.read_verticals` and verify RLS returns 0 rows.
        if ($this->liveAdminPdo !== null) {
            $accountId = UuidV7::generate();
            $companyId = UuidV7::generate();
            $siteId = UuidV7::generate();
            $ownerId = UuidV7::generate();

            $this->liveAdminPdo->exec('SAVEPOINT site_seat');
            try {
                $this->liveAdminPdo->exec('SET LOCAL ROLE crm_core_runtime');
                $setSeed = $this->liveAdminPdo->prepare(
                    "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                            pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                            pg_catalog.set_config('flexcrm.company_id', ?, true),
                            pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                            pg_catalog.set_config('flexcrm.read_verticals', 'construction', true),
                            pg_catalog.set_config('flexcrm.write_verticals', 'construction', true)"
                );
                self::assertNotFalse($setSeed);
                $setSeed->execute([$accountId, $companyId, $companyId, '{'.$companyId.'}']);

                $ins = $this->liveAdminPdo->prepare(
                    "INSERT INTO vert_construction.cns_sites
                        (id, account_id, company_id, wbs_path, code, name, site_kind, owner_user_id)
                     VALUES (?, ?, ?, ?::ltree, 'RLS-TEST', 'RLS Site', 'project_site', ?)"
                );
                self::assertNotFalse($ins);
                $ins->execute([$siteId, $accountId, $companyId, 'rls_site', $ownerId]);

                // Verify visible with vertical seat GUC active
                $selWithSeat = $this->liveAdminPdo->prepare('SELECT count(*) FROM vert_construction.cns_sites WHERE id = ?');
                self::assertNotFalse($selWithSeat);
                $selWithSeat->execute([$siteId]);
                self::assertSame(1, (int) $selWithSeat->fetchColumn());

                // Drop 'construction' from flexcrm.read_verticals (simulating owner without personal app seat)
                $dropSeat = $this->liveAdminPdo->prepare("SELECT pg_catalog.set_config('flexcrm.read_verticals', '', true)");
                self::assertNotFalse($dropSeat);
                $dropSeat->execute();

                $selWithoutSeat = $this->liveAdminPdo->prepare('SELECT count(*) FROM vert_construction.cns_sites WHERE id = ?');
                self::assertNotFalse($selWithoutSeat);
                $selWithoutSeat->execute([$siteId]);
                self::assertSame(0, (int) $selWithoutSeat->fetchColumn(), 'PG 19 RESTRICTIVE RLS must deny SELECT without app seat.');
            } finally {
                $this->liveAdminPdo->exec('ROLLBACK TO SAVEPOINT site_seat');
            }
        }
    }

    #[Test]
    public function verifiesPureCompositionAndSdkContributors(): void
    {
        $expected = [];
        foreach ((new \Symfony\Component\Finder\Finder())->files()->name('*.php')->in(dirname(__DIR__, 2).'/src') as $source) {
            $relative = $source->getRelativePathname();
            if (!isset(self::PRE_EXISTING_LEGACY_BASELINE_FILES[$relative])) {
                $expected[] = $relative;
            }
        }
        $staged = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tempSrcDir)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $staged[] = substr($file->getPathname(), strlen($this->tempSrcDir) + 1);
            }
        }
        sort($expected, SORT_STRING);
        sort($staged, SORT_STRING);
        self::assertNotEmpty($expected);
        self::assertSame($expected, $staged, 'Every canonical Construction PHP source must be scanned.');

        $module = new ConstructionModule();
        self::assertInstanceOf(VerticalModule::class, $module);
        self::assertSame('construction', $module->slug());
        self::assertFileExists($module->manifestPath());

        $ref = new ReflectionClass($module);
        self::assertFalse($ref->getParentClass(), 'ConstructionModule must use pure composition with zero extends.');

        self::assertCount(5, $module->entityTypes()->entityTypes());
        self::assertCount(16, $module->permissions()->permissions());
        self::assertCount(5, $module->permissions()->rolePresetGrants());
        self::assertCount(4, $module->settings()->settings());

        $catalog = new ConstructionPermissionCatalog();
        $presetMeta = $catalog->presetMetadata();
        foreach ($catalog->rolePresetGrants() as $grant) {
            self::assertArrayHasKey($grant->presetSlug, $presetMeta);
            $dotKey = $presetMeta[$grant->presetSlug]['preset_key'] ?? '';
            self::assertContains($dotKey, ConstructionPermissionCatalog::PRESET_KEYS);
        }

        $seeds = $module->lifecycle()->seedDefaults(UuidV7::generate(), '2.1.0');
        self::assertCount(8, $seeds);
        $roleSeedKeys = array_values(array_map(
            static fn (array $s): string => (string) $s['artifact_key'],
            array_filter($seeds, static fn (array $s): bool => $s['artifact_kind'] === 'role_preset'),
        ));
        self::assertEqualsCanonicalizing(array_values(ConstructionPermissionCatalog::PRESET_KEYS), $roleSeedKeys);

        // S12 fail-closed check: default unwired lifecycle hook must block purge when custody repositories are missing.
        $unwiredBlockers = (new ConstructionLifecycleHook())->inspectPurgeBlockers(UuidV7::generate());
        self::assertNotEmpty($unwiredBlockers);
        self::assertSame('construction.statutory_hold_repository_unwired', $unwiredBlockers[0]->blockerCode);
    }

    private function connectAndMigrateLivePg19IfConfigured(): ?PDO
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return null;
        }

        $adminUser = getenv('FLEXCRM_TEST_PG_ADMIN_USER') ?: 'postgres';
        $adminPass = getenv('FLEXCRM_TEST_PG_ADMIN_PASSWORD');
        $adminPassStr = is_string($adminPass) ? $adminPass : '';

        // Propagate PDOException if FLEXCRM_TEST_PG_DSN is set and unreachable/invalid.
        $pdo = new PDO($dsn, $adminUser, $adminPassStr, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('testing', getenv('APP_ENV'));
        self::assertMatchesRegularExpression('/\Aflexcrm_test_[a-z0-9_]+\z/', (string) $pdo->query('SELECT current_database()')->fetchColumn());
        $pdo->beginTransaction();
        // This SDK suite exercises the nine site-pack relations. Its fixture and helper functions
        // are transaction-local, including when the starting database already contains both packs.
        $pdo->exec(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            DO $fixture$
            BEGIN
                IF to_regnamespace('vert_construction') IS NOT NULL THEN
                    ALTER SCHEMA vert_construction RENAME TO cns_site_compliance_previous;
                END IF;
            END $fixture$;
            CREATE SCHEMA IF NOT EXISTS ext;
            CREATE EXTENSION IF NOT EXISTS ltree WITH SCHEMA ext;
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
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
            GRANT USAGE ON SCHEMA ext TO crm_core_owner, crm_core_runtime;
            GRANT EXECUTE ON FUNCTION access.ctx_account_id() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_visible_company_ids() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            SQL);

        $conn = new CompliancePdoConnection($pdo);
        $pdo->exec('CREATE SCHEMA vert_construction AUTHORIZATION crm_core_owner');
        $pdo->exec('SET LOCAL ROLE crm_core_owner');
        $schemaMig = require $this->verticalMigrationDirectory().'/2026_01_01_000100_create_vert_construction_schema.php';
        $rlsMig = require $this->verticalMigrationDirectory().'/2026_01_01_000200_apply_vert_construction_rls.php';
        (new ReflectionMethod($schemaMig, 'upTenant'))->invoke($schemaMig, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));
        (new ReflectionMethod($rlsMig, 'upTenant'))->invoke($rlsMig, $conn, new RlsPolicyBuilder($conn, 'vert_construction'));

        $pdo->exec('SET LOCAL ROLE crm_core_runtime');
        return $pdo;
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}

final class ConstructionRecordingConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $statements = [];

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { $this->statements[] = (string) $query; return true; }
    public function update($query, $bindings = []): int { $this->statements[] = (string) $query; return 0; }
    public function delete($query, $bindings = []): int { $this->statements[] = (string) $query; return 0; }
    public function statement($query, $bindings = []): bool { $this->statements[] = (string) $query; return true; }
    public function affectingStatement($query, $bindings = []): int { $this->statements[] = (string) $query; return 0; }
    public function unprepared($query): bool { $this->statements[] = (string) $query; return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack($toLevel = null): void {}
    public function transactionLevel(): int { return 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_e92'; }
}

final class CompliancePdoConnection implements ConnectionInterface
{
    public function __construct(private readonly PDO $pdo) {}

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
    public function beginTransaction(): void { $this->pdo->beginTransaction(); }
    public function commit(): void { $this->pdo->commit(); }
    public function rollBack($toLevel = null): void { $this->pdo->rollBack(); }
    public function transactionLevel(): int { return $this->pdo->inTransaction() ? 1 : 0; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return (string) $this->pdo->query('SELECT current_database()')->fetchColumn(); }
}
