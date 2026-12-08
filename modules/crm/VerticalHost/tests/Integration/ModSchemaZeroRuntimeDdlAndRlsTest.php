<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Integration;

use App\Tenancy\FlexCrmTenantSqlTransaction;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Actions\DisableAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\DisableAppInput;
use FlexCrm\Modules\VerticalHost\Application\Actions\InstallAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\InstallAppInput;
use FlexCrm\Modules\VerticalHost\Application\Actions\UpgradeAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\UpgradeAppInput;
use FlexCrm\Modules\VerticalHost\Application\Services\ThreeWaySeedSynchronizer;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\Entities\SeededArtifact;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgInstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgSeededArtifactRepository;
use FlexChassis\Testing\Verticals\VerticalComplianceSuite;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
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
    '/packages/kernel/src/Entitlements/EntitlementDecision.php',
    '/packages/kernel/src/Entitlements/TariffGatePort.php',
    '/packages/kernel/src/Database/RlsPolicyBuilder.php',
    '/packages/kernel/src/Database/FlexTenantMigration.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Attributes/FromRoute.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/packages/sdk/src/Verticals/VerticalModule.php',
    '/apps/crm/app/Tenancy/FlexCrmTenantSqlTransaction.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/SeededArtifact.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php',
    '/modules/crm/VerticalHost/src/Domain/Events/AppInstalledV1.php',
    '/modules/crm/VerticalHost/src/Domain/Events/AppLifecycleChangedV1.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/SeededArtifactRepository.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/VerticalRegistry.php',
    '/modules/crm/VerticalHost/src/Application/Services/ThreeWaySeedSynchronizer.php',
    '/modules/crm/VerticalHost/src/Application/Services/VerticalCoreWiringOrchestrator.php',
    '/modules/crm/VerticalHost/src/Application/Actions/InstallAppInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/InstallAppOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/InstallAppAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/UpgradeAppInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/UpgradeAppOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/UpgradeAppAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/DisableAppInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/DisableAppOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/DisableAppAction.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Packman/CompiledVerticalRegistry.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Persistence/PgInstalledAppRepository.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Persistence/PgSeededArtifactRepository.php',
] as $relFile) {
    if (is_file($repoRoot.$relFile)) {
        require_once $repoRoot.$relFile;
    }
}

final class ModSchemaZeroRuntimeDdlAndRlsTest extends TestCase
{
    private const string ACCOUNT_A = '0194f3a0-0901-7000-8000-000000000101';
    private const string ACCOUNT_B = '0194f3a0-0901-7000-8000-000000000102';
    private const string COMPANY_A = '0194f3a0-0901-7000-8000-000000000103';
    private const string ACTOR_A = '0194f3a0-0901-7000-8000-000000000104';

    #[Test]
    #[DataProvider('invalidOfflinePolicies')]
    public function offlineVerticalComplianceRequiresForceAndEveryCommandInitPlan(string $missing, string $message): void
    {
        $dir = sys_get_temp_dir().'/vertical-rls-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        $path = $dir.'/schema.sql';
        $db = $this->createStub(ConnectionInterface::class);
        $policies = (new RlsPolicyBuilder($db, 'vert_fixture'))->applyVerticalPolicies(
            schema: 'vert_fixture',
            table: 'records',
            verticalSlug: 'fixture',
            runtimeRole: 'tenant_runtime',
            execute: false,
        );
        try {
            $ddl = "CREATE TABLE vert_fixture.records (id uuid);\n".implode("\n", $policies);
            if ($missing === 'FORCE') {
                $ddl = str_replace('FORCE ROW LEVEL SECURITY', 'NO FORCE ROW LEVEL SECURITY', $ddl);
            } else {
                $ddl = preg_replace('/(AS RESTRICTIVE FOR SELECT [^;]*?)\bUSING \([^;]*;/', '$1USING (true);', $ddl);
            }
            self::assertNotFalse(file_put_contents($path, $ddl));
            $suite = new class('testCompliance03FourPlusFourInitPlanRls', $dir) extends VerticalComplianceSuite {
                public function __construct(string $name, private readonly string $dir) { parent::__construct($name); }
                protected function verticalSlug(): string { return 'fixture'; }
                protected function verticalMigrationDirectory(): string { return $this->dir; }
                protected function verticalSourceDirectory(): string { return $this->dir; }
                protected function verticalManifestPath(): string { return ''; }
                protected function attemptAppEntryAsOwnerWithoutPersonalSeat(): int { return 403; }
            };

            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage($message);
            $suite->testCompliance03FourPlusFourInitPlanRls();
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function invalidOfflinePolicies(): array
    {
        return [
            'force disabled' => ['FORCE', 'must FORCE RLS'],
            'missing select InitPlan' => ['SELECT', 'four RESTRICTIVE InitPlan policies'],
        ];
    }

    #[Test]
    public function installAndUpgradeSucceedUnderCrmCoreRuntime(): void
    {
        $repoRoot = dirname(__DIR__, 5);
        $migration = require $repoRoot.'/apps/crm/database/migrations/mod/2026_09_01_000100_create_mod_schema_and_rls.php';

        // 1. Verify `mod` migration DDL + 4 InitPlan FORCE RLS policies + 0 `mod.app_seat_assignments`
        $recorder = new ModRecordingConnection();
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $recorder, new RlsPolicyBuilder($recorder, 'mod'));

        $ddl = implode("\n", $recorder->statements);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS mod.installed_apps', $ddl);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS mod.seeded_artifacts', $ddl);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS mod.lifecycle_events', $ddl);
        self::assertStringNotContainsString('app_seat_assignments', $ddl, 'CF-11 forbids mod.app_seat_assignments.');
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $ddl);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $ddl);
        self::assertStringContainsString('(SELECT access.ctx_account_id())', $ddl);
        self::assertStringNotContainsString('CREATE SCHEMA IF NOT EXISTS access', $ddl, 'S15 forbids cross-schema access DDL inside mod migration.');
        self::assertStringNotContainsString('CREATE OR REPLACE FUNCTION access.', $ddl, 'S15 forbids mutating access.* functions inside mod migration.');
        self::assertStringNotContainsString('GRANT USAGE ON SCHEMA access', $ddl, 'S15 forbids access schema grants inside mod migration.');
        self::assertStringNotContainsString('GRANT CREATE ON SCHEMA mod TO crm_core_runtime', $ddl);
        self::assertStringNotContainsString('GRANT ALL ON SCHEMA mod TO crm_core_runtime', $ddl);

        // 2. Verify RlsPolicyBuilder::applyVerticalPolicies() generates 4 PERMISSIVE + 4 RESTRICTIVE InitPlan policies
        $vertRlsBuilder = new RlsPolicyBuilder($recorder, 'vert_hospitality');
        $vertPolicies = $vertRlsBuilder->applyVerticalPolicies(
            schema: 'vert_hospitality',
            table: 'htl_reservations',
            verticalSlug: 'hospitality',
            runtimeRole: 'crm_core_runtime',
            gucPrefix: 'flexcrm',
            scopeGucNoun: 'company',
            execute: false,
        );

        $permissive = array_values(array_filter($vertPolicies, static fn (string $s): bool => str_contains($s, 'AS PERMISSIVE')));
        $restrictive = array_values(array_filter($vertPolicies, static fn (string $s): bool => str_contains($s, 'AS RESTRICTIVE')));
        self::assertCount(4, $permissive);
        self::assertCount(4, $restrictive);
        foreach ([...$permissive, ...$restrictive] as $sql) {
            self::assertStringContainsString('(SELECT ', $sql);
        }
        $restrictiveSql = implode("\n", $restrictive);
        self::assertStringContainsString("current_setting('flexcrm.read_verticals'", $restrictiveSql);
        self::assertStringContainsString("current_setting('flexcrm.write_verticals'", $restrictiveSql);
        self::assertStringNotContainsString("= ANY((SELECT pg_catalog.string_to_array", $restrictiveSql);
        self::assertStringContainsString(
            "(SELECT 'hospitality' = ANY(pg_catalog.string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.read_verticals', true), ''), ',')))",
            $restrictiveSql,
        );

        // 3. Verify InstallAppAction + UpgradeAppAction execute strictly DML (0 runtime DDL!)
        $dmlConn = new ModInMemoryRuntimeConnection();
        $appRepo = new PgInstalledAppRepository($dmlConn);
        $seedRepo = new PgSeededArtifactRepository($dmlConn);
        $sync = new ThreeWaySeedSynchronizer($seedRepo);

        $manifestV1 = $this->sampleHospitalityManifest('1.0.0', ['hospitality.reservation.read']);
        $regV1 = new CompiledVerticalRegistry(['hospitality' => $manifestV1]);
        $tariffGate = $this->allowAllTariffGate();
        $emittedEvents = [];
        $installAction = new InstallAppAction(
            installedApps: $appRepo,
            registry: $regV1,
            seedSynchronizer: $sync,
            tariffGate: $tariffGate,
            eventPublisher: static function (object $event) use (&$emittedEvents): void {
                $emittedEvents[] = $event;
            },
        );

        $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A);

        // Fail closed when TariffGatePort is unbound
        try {
            $_failClosed = (new InstallAppAction($appRepo, $regV1, $sync))->execute(new InstallAppInput('hospitality'), $ctx);
            self::fail('Expected DomainProblem 403 when TariffGatePort is missing.');
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.tariff_slot_required', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        $installedOut = $installAction->execute(new InstallAppInput('hospitality'), $ctx);
        self::assertSame(AppLifecycleState::Active, $installedOut->lifecycleState);
        self::assertSame('1.0.0', $installedOut->installedVersion);
        self::assertCount(3, $emittedEvents, 'InstallAppAction must emit 2x AppLifecycleChangedV1 + 1x AppInstalledV1.');

        $manifestV2 = $this->sampleHospitalityManifest('1.1.0', ['hospitality.reservation.read', 'hospitality.folio.read']);
        $regV2 = new CompiledVerticalRegistry(['hospitality' => $manifestV2]);
        $upgradeAction = new UpgradeAppAction($appRepo, $regV2, $sync);
        $upgradedOut = $upgradeAction->execute(new UpgradeAppInput('hospitality'), $ctx);
        self::assertSame('1.1.0', $upgradedOut->installedVersion);

        foreach ($dmlConn->executedSql as $sql) {
            self::assertDoesNotMatchRegularExpression(
                '/\b(?:CREATE|ALTER|DROP|TRUNCATE)\b/i',
                $sql,
                'InstallAppAction and UpgradeAppAction must execute zero runtime DDL under crm_core_runtime.',
            );
        }

        // 4. Live PG 19 execution + EXPLAIN InitPlan verification when PG 19 DSN is configured
        $livePdo = $this->connectLivePg19OrNull();
        if ($livePdo !== null) {
            $this->verifyLivePg19InstallUpgradeAndExplainInitPlan($livePdo, $migration);
        }
    }

    #[Test]
    public function blocksCrossTenantAndWriteWithoutWriteVerticalGuc(): void
    {
        // 1. Verify GUC computation: `read_only_over_quota` and `suspended_readonly` allow read ONLY, never write,
        // and missing entitlement state fails closed (read_verticals='', write_verticals='')!
        $gucsMissingEntitlement = FlexCrmTenantSqlTransaction::computeVerticalGucs(
            installedApps: [[
                'slug' => 'hospitality',
                'tariff_slot' => 'app:hospitality',
                'lifecycle_state' => 'active',
                'delivery_tier' => 'native_vertical',
            ]],
            seatAssignments: [[
                'slot_key' => 'app:hospitality',
                'status' => 'active',
                'pool_state' => 'active',
            ]],
            entitlementStates: [],
        );
        self::assertSame('', $gucsMissingEntitlement['read_verticals']);
        self::assertSame('', $gucsMissingEntitlement['write_verticals']);

        $gucsSuspended = FlexCrmTenantSqlTransaction::computeVerticalGucs(
            installedApps: [[
                'slug' => 'hospitality',
                'tariff_slot' => 'app:hospitality',
                'lifecycle_state' => 'suspended_readonly',
                'delivery_tier' => 'native_vertical',
            ]],
            seatAssignments: [[
                'slot_key' => 'app:hospitality',
                'status' => 'active',
                'pool_state' => 'active',
            ]],
            entitlementStates: [
                'app:hospitality' => ['read_allowed' => true, 'write_allowed' => true, 'state' => 'active'],
            ],
        );
        self::assertSame('hospitality', $gucsSuspended['read_verticals']);
        self::assertSame('', $gucsSuspended['write_verticals']);

        $gucsOverQuota = FlexCrmTenantSqlTransaction::computeVerticalGucs(
            installedApps: [[
                'slug' => 'hospitality',
                'tariff_slot' => 'app:hospitality',
                'lifecycle_state' => 'active',
                'delivery_tier' => 'native_vertical',
            ]],
            seatAssignments: [[
                'slot_key' => 'app:hospitality',
                'status' => 'read_only_excess',
                'pool_state' => 'over_quota_enforced',
            ]],
            entitlementStates: [
                'app:hospitality' => ['read_allowed' => true, 'write_allowed' => false, 'state' => 'over_quota_enforced'],
            ],
        );
        self::assertSame('hospitality', $gucsOverQuota['read_verticals']);
        self::assertSame('', $gucsOverQuota['write_verticals']);

        // 2. Verify DisableAppAction transitions to `suspended_readonly` with 0 deleted rows, and cross-tenant isolation
        $dmlConn = new ModInMemoryRuntimeConnection();
        $appRepo = new PgInstalledAppRepository($dmlConn);
        $seedRepo = new PgSeededArtifactRepository($dmlConn);
        $sync = new ThreeWaySeedSynchronizer($seedRepo);
        $reg = new CompiledVerticalRegistry(['hospitality' => $this->sampleHospitalityManifest('1.0.0', ['hospitality.reservation.read'])]);

        $ctxA = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A);
        $tariffGate = $this->allowAllTariffGate();
        $_inst = (new InstallAppAction($appRepo, $reg, $sync, $tariffGate))->execute(new InstallAppInput('hospitality'), $ctxA);

        // Tenant B sees 0 installed apps from Tenant A
        self::assertSame([], $appRepo->listForAccount(self::ACCOUNT_B));

        $disabledOut = (new DisableAppAction($appRepo))->execute(new DisableAppInput('hospitality'), $ctxA);
        self::assertSame(AppLifecycleState::SuspendedReadonly, $disabledOut->lifecycleState);
        self::assertSame(0, $disabledOut->deletedRowsCount);

        // Re-running InstallAppAction from `suspended_readonly` must fail closed (illegal transition to ProvisioningSeed)
        try {
            $_illegalInstall = (new InstallAppAction($appRepo, $reg, $sync, $tariffGate))->execute(new InstallAppInput('hospitality'), $ctxA);
            self::fail('Expected DomainProblem rejecting install from suspended_readonly.');
        } catch (DomainProblem $problem) {
            self::assertSame('vertical_host.invalid_lifecycle_transition', $problem->errorCode);
        }

        // 3. Live PG 19 FORCE RLS negative verification when PG 19 DSN is configured
        $livePdo = $this->connectLivePg19OrNull();
        if ($livePdo !== null) {
            $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/mod/2026_09_01_000100_create_mod_schema_and_rls.php';
            $this->verifyLivePg19CrossTenantAndWriteBlock($livePdo, $migration);
        }
    }

    private static function explainUsesInitPlan(string $explainJson): bool
    {
        $decoded = json_decode($explainJson, true, 512, JSON_THROW_ON_ERROR);
        $stack = [$decoded];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (!is_array($node)) {
                continue;
            }
            if (($node['Parent Relationship'] ?? null) === 'InitPlan') {
                return true;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $stack[] = $child;
                }
            }
        }

        return false;
    }

    private function connectLivePg19OrNull(): ?PDO
    {
        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        if (is_string($dsn) && $dsn !== '') {
            $user = getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres';
            $pass = getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '';

            return new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }

        $host = getenv('DB_HOST') ?: '';
        $port = getenv('DB_PORT') ?: '';
        if ($host !== '' && $port !== '' && $port !== '1' && getenv('CHASSIS_UNIT_TEST') !== '1') {
            $db = getenv('DB_DATABASE') ?: 'postgres';
            $user = getenv('DB_USERNAME') ?: 'postgres';
            $pass = getenv('DB_PASSWORD') ?: '';

            return new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 2,
            ]);
        }

        return null;
    }

    private function verifyLivePg19InstallUpgradeAndExplainInitPlan(PDO $pdo, object $migration): void
    {
        $this->bootstrapLivePgRolesAndSchemas($pdo, $migration);

        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE crm_core_runtime');
            $hasCreate = $pdo->query("SELECT pg_catalog.has_database_privilege('crm_core_runtime', pg_catalog.current_database(), 'CREATE')")->fetchColumn();
            self::assertContains($hasCreate, [false, 0, '0', 'f']);

            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.account_id', '".self::ACCOUNT_A."', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.active_company_id', '".self::COMPANY_A."', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.visible_company_ids', '{".self::COMPANY_A."}', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.read_verticals', 'hospitality', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.write_verticals', 'hospitality', true)");

            $pgConn = new PostgresConnection($pdo, (string) $pdo->query('SELECT current_database()')->fetchColumn());
            $appRepo = new PgInstalledAppRepository($pgConn);
            $seedRepo = new PgSeededArtifactRepository($pgConn);
            $sync = new ThreeWaySeedSynchronizer($seedRepo);
            $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A);

            $regV1 = new CompiledVerticalRegistry(['hospitality' => $this->sampleHospitalityManifest('1.0.0', ['hospitality.reservation.read'])]);
            $inst = (new InstallAppAction($appRepo, $regV1, $sync, $this->allowAllTariffGate()))->execute(new InstallAppInput('hospitality'), $ctx);
            self::assertSame(AppLifecycleState::Active, $inst->lifecycleState);

            $regV2 = new CompiledVerticalRegistry(['hospitality' => $this->sampleHospitalityManifest('1.1.0', ['hospitality.reservation.read', 'hospitality.folio.read'])]);
            $upg = (new UpgradeAppAction($appRepo, $regV2, $sync))->execute(new UpgradeAppInput('hospitality'), $ctx);
            self::assertSame('1.1.0', $upg->installedVersion);

            $explainMod = (string) $pdo->query('EXPLAIN (FORMAT JSON) SELECT id FROM mod.installed_apps')->fetchColumn();
            self::assertTrue(self::explainUsesInitPlan($explainMod), $explainMod);

            $explainVert = (string) $pdo->query('EXPLAIN (FORMAT JSON) SELECT id FROM vert_hospitality.htl_reservations')->fetchColumn();
            self::assertTrue(self::explainUsesInitPlan($explainVert), $explainVert);
        } finally {
            $pdo->rollBack();
        }
    }

    private function verifyLivePg19CrossTenantAndWriteBlock(PDO $pdo, object $migration): void
    {
        $this->bootstrapLivePgRolesAndSchemas($pdo, $migration);

        $rowId = UuidV7::generate();
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE crm_core_runtime');
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.account_id', '".self::ACCOUNT_A."', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.active_company_id', '".self::COMPANY_A."', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.visible_company_ids', '{".self::COMPANY_A."}', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.read_verticals', 'hospitality', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.write_verticals', 'hospitality', true)");

            $ins = $pdo->prepare('INSERT INTO vert_hospitality.htl_reservations (id, account_id, company_id, guest_ref) VALUES (?, ?, ?, ?)');
            $ins->execute([$rowId, self::ACCOUNT_A, self::COMPANY_A, 'GUEST-1']);

            // Cross-tenant Account B sees 0 rows
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.account_id', '".self::ACCOUNT_B."', true)");
            $countCross = (int) $pdo->query('SELECT count(*) FROM vert_hospitality.htl_reservations')->fetchColumn();
            self::assertSame(0, $countCross);

            // Switch back to Account A in read-only mode (`flexcrm.write_verticals = ''`)
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.account_id', '".self::ACCOUNT_A."', true)");
            $pdo->exec("SELECT pg_catalog.set_config('flexcrm.write_verticals', '', true)");

            // SELECT still succeeds
            self::assertSame(1, (int) $pdo->query('SELECT count(*) FROM vert_hospitality.htl_reservations')->fetchColumn());

            // INSERT under `write_verticals = ''` is rejected by RESTRICTIVE FORCE RLS.
            // PostgreSQL aborts the transaction on that error, so the denial is fenced
            // by a savepoint and the later zero-row UPDATE/DELETE still run.
            $pdo->exec('SAVEPOINT write_denied');
            try {
                $ins2 = $pdo->prepare('INSERT INTO vert_hospitality.htl_reservations (id, account_id, company_id, guest_ref) VALUES (?, ?, ?, ?)');
                $ins2->execute([UuidV7::generate(), self::ACCOUNT_A, self::COMPANY_A, 'GUEST-BLOCKED']);
                self::fail('Expected PG 19 RLS denial when flexcrm.write_verticals is empty.');
            } catch (PDOException $e) {
                self::assertSame('42501', $e->getCode());
                $pdo->exec('ROLLBACK TO SAVEPOINT write_denied');
            }
            $pdo->exec('RELEASE SAVEPOINT write_denied');

            // UPDATE under `write_verticals = ''` affects 0 rows and preserves original guest_ref
            $upd = $pdo->prepare('UPDATE vert_hospitality.htl_reservations SET guest_ref = ? WHERE id = ?');
            $upd->execute(['GUEST-TAMPERED', $rowId]);
            self::assertSame(0, $upd->rowCount());
            $checkGuest = $pdo->prepare('SELECT guest_ref FROM vert_hospitality.htl_reservations WHERE id = ?');
            $checkGuest->execute([$rowId]);
            self::assertSame('GUEST-1', $checkGuest->fetchColumn());

            // DELETE under `write_verticals = ''` affects 0 rows and preserves the row
            $del = $pdo->prepare('DELETE FROM vert_hospitality.htl_reservations WHERE id = ?');
            $del->execute([$rowId]);
            self::assertSame(0, $del->rowCount());
            self::assertSame(1, (int) $pdo->query('SELECT count(*) FROM vert_hospitality.htl_reservations')->fetchColumn());
        } finally {
            $pdo->rollBack();
        }
    }

    private function bootstrapLivePgRolesAndSchemas(PDO $pdo, object $migration): void
    {
        $pdo->exec(<<<'SQL'
            DO $$
            DECLARE
                r text;
            BEGIN
                FOREACH r IN ARRAY ARRAY['crm_core_owner', 'crm_core_runtime', 'crm_core_worker', 'crm_core_maintenance', 'flexcrm_archiver', 'flexcrm_replicator'] LOOP
                    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = r) THEN
                        EXECUTE format('CREATE ROLE %I NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS', r);
                    END IF;
                END LOOP;
            END $$;
            SQL);
        $dbName = (string) $pdo->query('SELECT current_database()')->fetchColumn();
        $pdo->exec(sprintf('REVOKE CREATE ON DATABASE "%s" FROM PUBLIC, crm_core_runtime', $dbName));

        // Standalone test fixture bootstrap for `access` schema & context functions (`mod` migration does NOT touch `access`)
        $pdo->exec(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner;

            CREATE OR REPLACE FUNCTION access.ctx_account_id()
                RETURNS uuid
                LANGUAGE sql
                STABLE
                PARALLEL SAFE
                SET search_path = pg_catalog, pg_temp
            AS $fn$
                SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            $fn$;

            CREATE OR REPLACE FUNCTION access.ctx_visible_company_ids()
                RETURNS uuid[]
                LANGUAGE sql
                STABLE
                PARALLEL SAFE
                SET search_path = pg_catalog, pg_temp
            AS $fn$
                SELECT COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[],
                    CASE
                        WHEN NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '') IS NOT NULL
                            THEN ARRAY[NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid]
                        WHEN NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') IS NOT NULL
                            THEN ARRAY[NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid]
                        ELSE ARRAY[]::uuid[]
                    END
                );
            $fn$;

            GRANT USAGE ON SCHEMA access TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_account_id() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_visible_company_ids() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            SQL);

        $pgConn = new PostgresConnection($pdo, $dbName);
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $pgConn, new RlsPolicyBuilder($pgConn, 'mod'));

        $pdo->exec('CREATE SCHEMA IF NOT EXISTS vert_hospitality AUTHORIZATION crm_core_owner');
        $pdo->exec('REVOKE ALL ON SCHEMA vert_hospitality FROM PUBLIC');
        $pdo->exec('GRANT USAGE ON SCHEMA vert_hospitality TO crm_core_runtime');
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS vert_hospitality.htl_reservations (
                id uuid PRIMARY KEY,
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                guest_ref text NOT NULL
            );
            ALTER TABLE vert_hospitality.htl_reservations OWNER TO crm_core_owner;
            DROP POLICY IF EXISTS p_htl_reservations_org_sel ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS p_htl_reservations_org_ins ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS p_htl_reservations_org_upd ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS p_htl_reservations_org_del ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS r_htl_reservations_vert_sel ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS r_htl_reservations_vert_ins ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS r_htl_reservations_vert_upd ON vert_hospitality.htl_reservations;
            DROP POLICY IF EXISTS r_htl_reservations_vert_del ON vert_hospitality.htl_reservations;
            SQL);

        $_applied = (new RlsPolicyBuilder($pgConn, 'vert_hospitality'))->applyVerticalPolicies(
            schema: 'vert_hospitality',
            table: 'htl_reservations',
            verticalSlug: 'hospitality',
            runtimeRole: 'crm_core_runtime',
            gucPrefix: 'flexcrm',
            scopeGucNoun: 'company',
            accountFunctionCall: 'access.ctx_account_id()',
            visibleScopesFunctionCall: 'access.ctx_visible_company_ids()',
            execute: true,
        );
    }

    private function allowAllTariffGate(): TariffGatePort
    {
        return new class implements TariffGatePort
        {
            public function withinRequest(Closure $work): mixed
            {
                return $work($this);
            }

            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return true;
            }

            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                return new EntitlementDecision(max(1, $minimumEpoch), false);
            }

            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): ?string
            {
                return null;
            }
        };
    }

    /**
     * @param list<string> $grants
     * @return array<string, mixed>
     */
    private function sampleHospitalityManifest(string $version, array $grants): array
    {
        return [
            'manifest_schema_version' => '2.0',
            'app_code' => 'axiomasoft.hospitality',
            'slug' => 'hospitality',
            'version' => $version,
            'delivery_tier' => 'native_vertical',
            'trust_tier' => 'first_party_native',
            'tariff_slot' => 'app:hospitality',
            'companion_external_slot' => null,
            'rest_prefix' => '/api/v1/apps/hospitality',
            'licensing' => [
                'mode' => 'per_seat_subset',
                'min_seats' => 1,
                'grace_period_days' => 14,
                'owner_bypass_forbidden' => true,
            ],
            'permissions' => [
                'requires_app_seat' => true,
                'catalog' => [
                    ['key' => 'hospitality.reservation.read', 'scope_support' => ['company'], 'fls_fields' => []],
                    ['key' => 'hospitality.folio.read', 'scope_support' => ['company'], 'fls_fields' => []],
                ],
                'role_presets' => [
                    [
                        'key' => 'hospitality.receptionist',
                        'seat_kind' => 'internal_crm_user',
                        'grants' => $grants,
                    ],
                ],
            ],
            'placements' => [],
        ];
    }

    private function makeContext(string $accountId, string $companyId, string $actorId): OperationContext
    {
        return new OperationContext(
            accountId: SdkUuidV7::fromString($accountId),
            activeCompanyId: SdkUuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: SdkUuidV7::fromString($actorId),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base', 'app:hospitality'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: 'idem-'.UuidV7::generate(),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}

final class ModRecordingConnection implements ConnectionInterface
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
    public function transactionLevel(): int { return 1; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_e91'; }
}

final class ModInMemoryRuntimeConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $executedSql = [];

    /** @var array<string, array<string, mixed>> */
    private array $apps = [];

    /** @var array<string, array<string, mixed>> */
    private array $artifacts = [];

    public function table($table, $as = null) { throw new \BadMethodCallException(); }
    public function raw($value) { return $value; }

    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
    {
        $rows = $this->select($query, $bindings, $useReadPdo);

        return $rows[0] ?? null;
    }

    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $sql = (string) $query;
        $this->executedSql[] = $sql;

        if (str_contains($sql, 'FROM mod.installed_apps')) {
            $accountId = (string) ($bindings[0] ?? '');
            if (str_contains($sql, 'AND slug = ?')) {
                $slug = (string) ($bindings[1] ?? '');
                $k = $accountId.'|'.$slug;

                return isset($this->apps[$k]) ? [(object) $this->apps[$k]] : [];
            }

            $out = [];
            foreach ($this->apps as $row) {
                if ($row['account_id'] === $accountId) {
                    $out[] = (object) $row;
                }
            }

            return $out;
        }

        if (str_contains($sql, 'FROM mod.seeded_artifacts')) {
            $accountId = (string) ($bindings[0] ?? '');
            $appId = (string) ($bindings[1] ?? '');
            $out = [];
            foreach ($this->artifacts as $row) {
                if ($row['account_id'] === $accountId && $row['installed_app_id'] === $appId) {
                    $out[] = (object) $row;
                }
            }

            return $out;
        }

        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { yield from []; }
    public function insert($query, $bindings = []): bool { return $this->statement($query, $bindings); }
    public function update($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }
    public function delete($query, $bindings = []): int { $this->statement($query, $bindings); return 0; }

    public function statement($query, $bindings = []): bool
    {
        $sql = (string) $query;
        $this->executedSql[] = $sql;

        if (str_contains($sql, 'INSERT INTO mod.installed_apps')) {
            $key = $bindings[1].'|'.$bindings[3];
            $existing = $this->apps[$key] ?? null;
            $this->apps[$key] = [
                'id' => $existing['id'] ?? $bindings[0],
                'account_id' => $bindings[1],
                'app_code' => $bindings[2],
                'slug' => $bindings[3],
                'delivery_tier' => $bindings[4],
                'trust_tier' => $bindings[5],
                'tariff_slot' => $bindings[6],
                'companion_external_slot' => $bindings[7],
                'lifecycle_state' => $bindings[8],
                'installed_version' => $bindings[9],
                'seed_checksum_sha256' => $bindings[10],
                'service_principal_id' => $bindings[11],
                'offboard_archive_s3_uri' => $bindings[12],
                'purge_eligible_after' => $bindings[13],
                'manifest_snapshot' => $bindings[14],
                'installed_by' => $existing['installed_by'] ?? $bindings[15],
                'installed_at' => $existing['installed_at'] ?? $bindings[16],
                'updated_at' => $bindings[17],
            ];
        } elseif (str_contains($sql, 'INSERT INTO mod.seeded_artifacts')) {
            $key = $bindings[1].'|'.$bindings[2].'|'.$bindings[3].'|'.$bindings[4];
            $existing = $this->artifacts[$key] ?? null;
            $this->artifacts[$key] = [
                'id' => $existing['id'] ?? $bindings[0],
                'account_id' => $bindings[1],
                'installed_app_id' => $bindings[2],
                'artifact_kind' => $bindings[3],
                'artifact_key' => $bindings[4],
                'target_entity_ref' => $bindings[5],
                'vendor_version' => $bindings[6],
                'vendor_payload_sha256' => $bindings[7],
                'current_payload_sha256' => $bindings[8],
                'synced_at' => $bindings[9],
            ];
        }

        return true;
    }

    public function affectingStatement($query, $bindings = []): int { $this->statement($query, $bindings); return 1; }
    public function unprepared($query): bool { $this->executedSql[] = (string) $query; return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack($toLevel = null): void {}
    public function transactionLevel(): int { return 1; }
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_e91'; }
}
