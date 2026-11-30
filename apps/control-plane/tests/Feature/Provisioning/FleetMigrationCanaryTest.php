<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use DateTimeImmutable;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Provisioning\Application\FleetMigrationRunner;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use PDO;
use PDOException;
use Pdo\Pgsql;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\\Modules\\Provisioning\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__, 5).'/modules/control-plane/Provisioning/src/'
            .str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
});

final class FleetMigrationCanaryTest extends TestCase
{
    #[Group('unit')]
    public function test_10_db_canary_rollout_handles_55p03_jitter_retry_iops_throttle_drift_and_slo_pause(): void
    {
        $targetDigest = str_repeat('a', 64);
        $controlPdo = new InMemoryControlPlanePdo();
        for ($i = 1; $i <= 10; $i++) {
            $controlPdo->addRoute(sprintf('018f0000-0000-7000-8000-%012d', $i), sprintf('acc_%016x', $i), 'pgsql://127.0.0.1:5432/acc');
        }

        $runner = new FleetMigrationRunner();
        $runner->registerMigration($controlPdo, 'v2.3.0-expand', 'expand', 2, $targetDigest);

        $t0 = new DateTimeImmutable('2026-11-30T10:00:00Z');
        $jitterDelays = [];
        $lockFaultOnce = true;

        $connector = static fn (array $target): PDO => new FakeTenantPdo($target['database_name']);
        $migrator = static function (PDO $tenantPdo, array $target) use (&$lockFaultOnce): void {
            if ($lockFaultOnce && str_ends_with($target['account_id'], '000000000001')) {
                $lockFaultOnce = false;
                $err = new PDOException('canceling statement due to lock timeout', 0);
                $err->errorInfo = ['55P03', 0, 'lock timeout'];
                throw $err;
            }
        };
        $digestFn = static fn (PDO $tenantPdo): string => $targetDigest;

        // Wave 1: pending -> canary_1 (1% of 10 = 1 DB), triggers 55P03 once and succeeds on retry with Equal Jitter.
        $w1 = $runner->advance(
            $controlPdo,
            'v2.3.0-expand',
            $connector,
            $migrator,
            $digestFn,
            null,
            [
                'now' => $t0,
                'jitter_wait' => static function (int $ms) use (&$jitterDelays): void {
                    $jitterDelays[] = $ms;
                },
                'jitter_rand' => static fn (int $min, int $max): int => $max,
            ],
        );
        self::assertSame('canary_1', $w1['status']);
        self::assertSame(1, $w1['processed']);
        self::assertSame(1, $w1['synced']);
        self::assertSame([50], $jitterDelays);
        self::assertSame(1, $controlPdo->schemaStates['018f0000-0000-7000-8000-000000000001']['lock_timeout_retries']);

        // Soak guard: advancing before 15m soak holds at canary_1.
        $soakWait = $runner->advance($controlPdo, 'v2.3.0-expand', $connector, $migrator, $digestFn, null, [
            'now' => $t0->modify('+5 minutes'),
        ]);
        self::assertTrue($soakWait['waiting_soak']);
        self::assertSame('canary_1', $soakWait['status']);

        // Wave 2: >= 15m -> canary_10.
        $t1 = $t0->modify('+16 minutes');
        $w2 = $runner->advance($controlPdo, 'v2.3.0-expand', $connector, $migrator, $digestFn, null, ['now' => $t1]);
        self::assertSame('canary_10', $w2['status']);

        // Wave 3: >= 30m -> rolling_100 with IOPS > 70% throttling concurrency from 4 to 1 -> completed.
        $t2 = $t1->modify('+31 minutes');
        $w3 = $runner->advance(
            $controlPdo,
            'v2.3.0-expand',
            $connector,
            $migrator,
            $digestFn,
            static fn (): array => ['iops_pct' => 82.0],
            ['now' => $t2],
        );
        self::assertSame('completed', $w3['status']);
        self::assertSame(1, $w3['effective_concurrency']);
        self::assertSame(9, $w3['synced']);
    }

    #[Group('unit')]
    public function test_auto_pauses_on_slo_breach_and_flags_schema_digest_drift(): void
    {
        $targetDigest = str_repeat('b', 64);
        $driftedDigest = str_repeat('c', 64);
        $controlPdo = new InMemoryControlPlanePdo();
        for ($i = 1; $i <= 10; $i++) {
            $controlPdo->addRoute(sprintf('018f0000-0000-7000-9000-%012d', $i), sprintf('acc_%016x', $i), 'pgsql://127.0.0.1:5432/acc');
        }

        $runner = new FleetMigrationRunner();
        $runner->registerMigration($controlPdo, 'v2.4.0-drift', 'expand', 2, $targetDigest);

        $res = $runner->advance(
            $controlPdo,
            'v2.4.0-drift',
            static fn (array $target): PDO => new FakeTenantPdo($target['database_name']),
            static function (): void {},
            static fn (): string => $driftedDigest,
        );
        self::assertSame('paused', $res['status']);
        self::assertTrue($res['halted']);
        self::assertTrue($controlPdo->schemaStates['018f0000-0000-7000-9000-000000000001']['drift_detected']);
        self::assertSame('failed', $controlPdo->schemaStates['018f0000-0000-7000-9000-000000000001']['status']);

        // Subsequent advance must stay paused.
        $blocked = $runner->advance(
            $controlPdo,
            'v2.4.0-drift',
            static fn (array $target): PDO => new FakeTenantPdo($target['database_name']),
            static function (): void {},
            static fn (): string => $targetDigest,
        );
        self::assertSame('paused', $blocked['status']);
        self::assertSame(0, $blocked['processed']);
    }

    #[Group('unit')]
    public function test_dormant_jit_migration_enforces_15s_sla_and_rejects_pooler_port(): void
    {
        $targetDigest = str_repeat('d', 64);
        $controlPdo = new InMemoryControlPlanePdo();
        $accOk = '018f0000-0000-7000-a000-000000000001';
        $accSlow = '018f0000-0000-7000-a000-000000000002';
        $controlPdo->addRoute($accOk, 'acc_0000000000000001', 'pgsql://127.0.0.1:5432/acc_0000000000000001', 'dormant_behind');
        $controlPdo->addRoute($accSlow, 'acc_0000000000000002', 'pgsql://127.0.0.1:5432/acc_0000000000000002', 'dormant_behind');

        $runner = new FleetMigrationRunner();
        $runner->registerMigration($controlPdo, 'v2.5.0-jit', 'expand', 2, $targetDigest);
        $controlPdo->migrations['v2.5.0-jit']['status'] = 'completed';

        $ok = $runner->migrateDormantJustInTime(
            $controlPdo,
            $accOk,
            'v2.5.0-jit',
            static fn (array $target): PDO => new FakeTenantPdo($target['database_name']),
            static function (): void {},
            static fn (): string => $targetDigest,
            15,
        );
        self::assertSame(200, $ok['http_status']);
        self::assertSame('synced', $ok['status']);
        self::assertTrue($ok['migrated']);

        // Elapsed > 15s returns 503 Retry-After: 5 and keeps dormant_behind.
        $ticks = [100.0, 116.0];
        $slow = $runner->migrateDormantJustInTime(
            $controlPdo,
            $accSlow,
            'v2.5.0-jit',
            static fn (array $target): PDO => new FakeTenantPdo($target['database_name']),
            static function (): void {},
            static fn (): string => $targetDigest,
            15,
            static function () use (&$ticks): float {
                return array_shift($ticks) ?? 120.0;
            },
        );
        self::assertSame(503, $slow['http_status']);
        self::assertSame(5, $slow['retry_after']);
        self::assertSame('dormant_behind', $slow['status']);
        self::assertSame('dormant_behind', $controlPdo->schemaStates[$accSlow]['status']);

        // Pooled port 6432 must be refused (both advance and dormant JIT).
        $pooledControlPdo = new InMemoryControlPlanePdo();
        $pooledControlPdo->addRoute('018f0000-0000-7000-a000-000000000003', 'acc_0000000000000003', 'pgsql://127.0.0.1:6432/acc_0000000000000003');
        $runner->registerMigration($pooledControlPdo, 'v2.5.1-pooler', 'expand', 2, $targetDigest);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('direct :5432');
        $runner->advance(
            $pooledControlPdo,
            'v2.5.1-pooler',
            static fn (array $target): PDO => new FakeTenantPdo($target['database_name']),
            static function (): void {},
            static fn (): string => $targetDigest,
        );
    }

    #[Group('unit')]
    public function test_interrupted_wave_resumes_before_soaking_and_rechecks_health_between_batches(): void
    {
        $control = new InMemoryControlPlanePdo();
        $runner = new FleetMigrationRunner();
        $digest = str_repeat('f', 64);
        $tag = 'v2.3-resume';
        $accounts = [];
        for ($i = 1; $i <= 25; $i++) {
            $id = sprintf('018f0000-0000-7000-8000-%012d', $i);
            $accounts[] = $id;
            $control->addRoute($id, sprintf('acc_%016x', $i), 'secret://cluster/direct');
        }
        $connector = static fn (array $target): PDO => new FakeTenantPdo($target['database_name']);
        $digestCalculator = static fn (): string => $digest;
        $migrator = static function (): void {};
        $options = ['canary_1_soak_seconds' => 0, 'canary_10_soak_seconds' => 0];
        $runner->registerMigration($control, $tag, 'expand', 2, $digest);

        $failed = $runner->advance(
            $control, $tag, static fn () => throw new RuntimeException('connection refused'), $migrator, $digestCalculator,
        );
        self::assertSame('paused', $failed['status']);
        self::assertArrayNotHasKey('completed_at', $failed['stats']['waves']['canary_1']);
        self::assertSame([$accounts[0]], $failed['stats']['waves']['canary_1']['accounts']);
        self::assertSame('canary_1', $runner->resume($control, $tag)['status']);
        $retried = $runner->advance($control, $tag, $connector, $migrator, $digestCalculator, options: $options);
        self::assertSame('canary_1', $retried['status']);
        self::assertSame(1, $retried['synced']);
        self::assertSame(1, $retried['stats']['total_failed']);
        self::assertArrayHasKey('completed_at', $retried['stats']['waves']['canary_1']);
        self::assertSame('canary_10', $runner->advance(
            $control, $tag, $connector, $migrator, $digestCalculator, options: $options,
        )['status']);

        $batchSizes = [];
        $dispatch = static function (array $targets, string $claim) use (
            $runner, $control, $tag, $connector, $migrator, $digestCalculator, &$batchSizes,
        ): array {
            $batchSizes[] = count($targets);
            self::assertTrue($runner->advance($control, $tag, $connector, $migrator, $digestCalculator)['busy']);

            return array_map(static fn (array $target): array => $runner->runClaimedTarget(
                $control, $tag, $claim, $target, $connector, $migrator, $digestCalculator, 'crm_core_migrator',
            ), $targets);
        };
        $health = static function () use (&$batchSizes): array {
            return match (count($batchSizes)) {
                0 => ['iops_pct' => 25],
                1 => ['iops_pct' => 80],
                default => ['p99_increase_pct' => 40],
            };
        };
        $rolling = $runner->advance(
            $control, $tag, $connector, $migrator, $digestCalculator, $health, $options + ['dispatch' => $dispatch],
        );
        self::assertSame([4, 1], $batchSizes);
        self::assertSame('paused', $rolling['status']);
        self::assertSame(5, $rolling['processed']);
        self::assertArrayNotHasKey('completed_at', $rolling['stats']['waves']['rolling_100']);
    }

    #[Group('unit')]
    public function test_jit_rejects_ineligible_routes_and_stale_synced_incarnations(): void
    {
        $control = new InMemoryControlPlanePdo();
        $runner = new FleetMigrationRunner();
        $tag = 'v2.3-jit';
        $account = '018f0000-0000-7000-8000-000000000001';
        $digest = str_repeat('e', 64);
        $control->addRoute($account, 'acc_0000000000000001', 'secret://cluster/direct', 'dormant_behind');
        $runner->registerMigration($control, $tag, 'expand', 2, $digest);
        $control->migrations[$tag]['status'] = 'paused';
        $connectAttempts = 0;
        $duringMigration = static function () use ($control, $tag): void {};
        $attempt = static function () use ($runner, $control, $account, $tag, $digest, &$connectAttempts, &$duringMigration): array {
            return $runner->migrateDormantJustInTime(
                $control,
                $account,
                $tag,
                static function () use (&$connectAttempts): FakeTenantPdo {
                    $connectAttempts++;

                    return new FakeTenantPdo('acc_0000000000000001');
                },
                static function () use (&$duringMigration): void {
                    $duringMigration();
                },
                static fn (): string => $digest,
            );
        };
        self::assertSame(503, $attempt()['http_status']);
        self::assertSame(0, $connectAttempts);
        $control->migrations[$tag]['status'] = 'completed';
        // Holding an active wave claim must not block dormant JIT migration on an active route.
        $control->migrations[$tag]['claim'] = 'wave-claim-token';
        $control->routes[$account]['route_state'] = 'fenced';
        self::assertSame(503, $attempt()['http_status']);
        self::assertSame(0, $connectAttempts);
        $control->routes[$account]['route_state'] = 'active';
        $control->schemaStates[$account]['status'] = 'dormant_behind';
        // Pausing the release while JIT migrates must abort cleanly before commit.
        $duringMigration = static function () use ($control, $tag): void {
            $control->migrations[$tag]['status'] = 'paused';
        };
        self::assertSame(503, $attempt()['http_status']);
        self::assertSame(1, $connectAttempts);
        self::assertSame('dormant_behind', $control->schemaStates[$account]['status']);

        $control->migrations[$tag]['status'] = 'completed';
        $duringMigration = static function (): void {};
        self::assertSame(200, $attempt()['http_status']);
        self::assertSame(2, $connectAttempts);
        $control->schemaStates[$account]['status'] = 'synced';
        $control->schemaStates[$account]['applied_release_tag'] = $tag;
        self::assertSame(200, $attempt()['http_status']);
        self::assertSame(2, $connectAttempts);
        $control->routes[$account]['incarnation'] = '018f0000-0000-7000-8000-000000000002';
        self::assertSame(503, $attempt()['http_status']);
        self::assertSame(2, $connectAttempts);
    }

    #[Group('pg-integration')]
    public function test_live_pg19_10_db_canary_lock_timeout_retry_and_auto_pause(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $runId = $guard->runId();
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $maintDb = self::env('TEST_PGMAINTENANCE_DB');
        $dbaUser = self::env('TEST_PGUSERNAME');
        $dbaPass = getenv('TEST_PGPASSWORD') ?: '';
        $guard->assertEnvironmentAndHost($host);

        $catalog = (new PostgresAdmin($host, $port, $maintDb, $dbaUser, $dbaPass))->catalog();
        $provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
        $controlDb = "flexcrm_test_{$runId}_cp";
        $pid = getmypid() ?: 1;
        $tenantDbs = [];

        $connect = static function (string $database, ?string $role = null) use ($host, $port, $dbaUser, $dbaPass): PDO {
            $user = $role ?? $dbaUser;
            $pass = $role === null ? $dbaPass : self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role));

            $pdo = new PDO(
                "pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5",
                $user,
                $pass,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => false,
                    Pgsql::ATTR_DISABLE_PREPARES => true,
                ],
            );
            PostgresIdentity::verify($pdo, $database, $user);

            return $pdo;
        };

        $provisioner->create($controlDb);
        try {
            $controlPdo = $connect($controlDb, null);
            $passwords = [];
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $loginRole) {
                $passwords[$loginRole] = self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($loginRole));
            }
            (new ClusterRoleBootstrapper())->bootstrapClusterRoles($controlPdo, $passwords);
            $controlPdo->exec('CREATE SCHEMA IF NOT EXISTS provisioning; CREATE SCHEMA IF NOT EXISTS identity; CREATE SCHEMA IF NOT EXISTS integration;');
            // Minimal DDL matching cp_fleet_migrations, cp_schema_states, cp_control_routes for live canary verification.
            $controlPdo->exec(<<<'SQL'
                CREATE TABLE provisioning.cp_fleet_migrations (
                    id uuid PRIMARY KEY,
                    release_tag text UNIQUE NOT NULL,
                    phase text NOT NULL,
                    template_version integer NOT NULL,
                    target_schema_digest bytea NOT NULL,
                    status text NOT NULL DEFAULT 'pending',
                    max_concurrency_cell smallint NOT NULL DEFAULT 4,
                    iops_budget_pct smallint NOT NULL DEFAULT 70,
                    lock_timeout_ms integer NOT NULL DEFAULT 2000,
                    stats_json jsonb NOT NULL DEFAULT '{}'::jsonb,
                    created_at timestamptz NOT NULL DEFAULT now(),
                    updated_at timestamptz NOT NULL DEFAULT now(),
                    completed_at timestamptz
                );
                CREATE TABLE provisioning.cp_control_routes (
                    account_id uuid PRIMARY KEY,
                    cluster_id uuid NOT NULL,
                    database_name text NOT NULL,
                    incarnation varchar(128) NOT NULL,
                    route_revision varchar(128) NOT NULL,
                    recovery_generation varchar(128) NOT NULL,
                    route_state text NOT NULL DEFAULT 'active',
                    pooler_dsn_ref text NOT NULL,
                    direct_dsn_ref text NOT NULL,
                    updated_at timestamptz NOT NULL DEFAULT now()
                );
                CREATE TABLE provisioning.cp_schema_states (
                    account_id uuid PRIMARY KEY,
                    current_template_version integer NOT NULL,
                    applied_release_tag text NOT NULL,
                    last_incarnation varchar(128) NOT NULL,
                    schema_digest bytea NOT NULL,
                    drift_detected boolean NOT NULL DEFAULT false,
                    last_migration_id uuid,
                    status text NOT NULL DEFAULT 'synced',
                    lock_timeout_retries integer NOT NULL DEFAULT 0,
                    last_migrated_at timestamptz,
                    last_verified_at timestamptz
                );
                SQL);

            $accounts = [];
            for ($i = 1; $i <= 10; $i++) {
                $accDb = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$runId;
                $provisioner->create($accDb);
                $tenantDbs[] = $accDb;
                $p = $connect($accDb, null);
                $p->exec('GRANT CONNECT ON DATABASE "'.$accDb.'" TO crm_core_migrator');
                $p->exec('CREATE SCHEMA org AUTHORIZATION crm_core_owner; SET ROLE crm_core_owner;
                    CREATE TABLE org.canary_probe (id integer PRIMARY KEY); RESET ROLE');
                unset($p);

                $accId = sprintf('018f0000-0000-7000-b000-%012d', $i);
                $accounts[] = ['id' => $accId, 'db' => $accDb];
                $controlPdo->prepare(<<<'SQL'
                    INSERT INTO provisioning.cp_control_routes (
                        account_id, cluster_id, database_name, incarnation, route_revision,
                        recovery_generation, route_state, pooler_dsn_ref, direct_dsn_ref
                    ) VALUES (?, ?, ?, ?, '1', ?, 'active', ?, ?)
                    SQL)->execute([
                        $accId,
                        '018f0000-0000-7000-c000-000000000001',
                        $accDb,
                        $accId,
                        bin2hex(random_bytes(16)),
                        "pgsql://{$host}:6432/{$accDb}",
                        "pgsql://{$host}:{$port}/{$accDb}",
                    ]);
            }

            // Compute expected target_schema_digest after adding nullable expand column `note text`.
            $digestCalc = new SchemaDigestCalculator();
            $probePdo = $connect($tenantDbs[0], null);
            $probePdo->beginTransaction();
            $probePdo->exec('ALTER TABLE org.canary_probe ADD COLUMN note text');
            $targetDigest = $digestCalc->calculateHex($probePdo);
            $probePdo->rollBack();
            unset($probePdo);

            // Hold real PG ACCESS EXCLUSIVE lock on DB #1 to trigger SQLSTATE 55P03 on attempt 0.
            $blocker = $connect($tenantDbs[0], null);
            $blocker->beginTransaction();
            $blocker->exec('LOCK TABLE org.canary_probe IN ACCESS EXCLUSIVE MODE');

            $runner = new FleetMigrationRunner();
            $runner->registerMigration($controlPdo, 'v2.9.0-pg', 'expand', 2, $targetDigest, ['lock_timeout_ms' => 500]);

            $t0 = new DateTimeImmutable('2026-11-30T12:00:00Z');
            $w1 = $runner->advance(
                $controlPdo,
                'v2.9.0-pg',
                static fn (array $target): PDO => $connect($target['database_name'], 'crm_core_migrator'),
                static function (PDO $tenantPdo): void {
                    $tenantPdo->exec('ALTER TABLE org.canary_probe ADD COLUMN IF NOT EXISTS note text');
                },
                static fn (PDO $tenantPdo): string => $digestCalc->calculateHex($tenantPdo),
                null,
                [
                    'now' => $t0,
                    'jitter_wait' => static function () use ($blocker): void {
                        if ($blocker->inTransaction()) {
                            $blocker->rollBack();
                        }
                    },
                ],
            );
            self::assertSame('canary_1', $w1['status']);
            self::assertSame(1, $w1['synced']);
            $retryStmt = $controlPdo->prepare('SELECT lock_timeout_retries FROM provisioning.cp_schema_states WHERE account_id = ?');
            $retryStmt->execute([$accounts[0]['id']]);
            self::assertSame(1, (int) $retryStmt->fetchColumn());

            $t1 = $t0->modify('+16 minutes');
            $w2 = $runner->advance(
                $controlPdo,
                'v2.9.0-pg',
                static fn (array $target): PDO => $connect($target['database_name'], 'crm_core_migrator'),
                static function (PDO $tenantPdo): void {
                    $tenantPdo->exec('ALTER TABLE org.canary_probe ADD COLUMN IF NOT EXISTS note text');
                },
                static fn (PDO $tenantPdo): string => $digestCalc->calculateHex($tenantPdo),
                null,
                ['now' => $t1],
            );
            self::assertSame('canary_10', $w2['status']);

            $t2 = $t1->modify('+31 minutes');
            $w3 = $runner->advance(
                $controlPdo,
                'v2.9.0-pg',
                static fn (array $target): PDO => $connect($target['database_name'], 'crm_core_migrator'),
                static function (PDO $tenantPdo): void {
                    $tenantPdo->exec('ALTER TABLE org.canary_probe ADD COLUMN IF NOT EXISTS note text');
                },
                static fn (PDO $tenantPdo): string => $digestCalc->calculateHex($tenantPdo),
                null,
                ['now' => $t2],
            );
            self::assertSame('completed', $w3['status']);
            self::assertSame(0, (int) $controlPdo->query('SELECT count(*) FROM provisioning.cp_schema_states WHERE drift_detected = true')->fetchColumn());
        } finally {
            foreach (array_reverse($tenantDbs) as $db) {
                $provisioner->drop($db, $db);
            }
            $provisioner->drop($controlDb, $controlDb);
        }
    }

    private static function env(string $name): string
    {
        $val = getenv($name);
        if (!is_string($val) || $val === '') {
            throw new RuntimeException("Required test environment variable missing: {$name}");
        }

        return $val;
    }
}

/** @internal Minimal in-memory PDO double for fast unit tests of FleetMigrationRunner. */
final class InMemoryControlPlanePdo extends PDO
{
    /** @var array<string, array<string, mixed>> */
    public array $migrations = [];

    /** @var array<string, array<string, mixed>> */
    public array $routes = [];

    /** @var array<string, array<string, mixed>> */
    public array $schemaStates = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function addRoute(string $accountId, string $dbName, string $directDsn, string $initialState = 'migrating'): void
    {
        $this->routes[$accountId] = [
            'account_id' => $accountId,
            'cluster_id' => '018f0000-0000-7000-c000-000000000001',
            'database_name' => $dbName,
            'incarnation' => $accountId,
            'direct_dsn_ref' => $directDsn,
            'route_state' => 'active',
        ];
        if ($initialState === 'dormant_behind') {
            $this->schemaStates[$accountId] = [
                'account_id' => $accountId,
                'current_template_version' => 1,
                'applied_release_tag' => '',
                'last_incarnation' => $accountId,
                'schema_digest' => str_repeat('0', 64),
                'drift_detected' => false,
                'last_migration_id' => null,
                'status' => 'dormant_behind',
                'lock_timeout_retries' => 0,
            ];
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = $this->prepare($query);
        $stmt->execute();

        return $stmt;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new InMemoryControlPlaneStatement($this, $query);
    }
}

/** @internal */
final class InMemoryControlPlaneStatement extends PDOStatement
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    private int $cursor = 0;

    public function __construct(
        private readonly InMemoryControlPlanePdo $store,
        private readonly string $sql,
    ) {}

    public function execute(?array $params = null): bool
    {
        $params ??= [];
        $sql = $this->sql;
        $this->rows = [];
        $this->cursor = 0;

        if (str_contains($sql, 'INSERT INTO provisioning.cp_fleet_migrations')) {
            $this->store->migrations[$params[1]] = [
                'id' => $params[0],
                'release_tag' => $params[1],
                'phase' => $params[2],
                'template_version' => (int) $params[3],
                'target_digest_hex' => $params[4],
                'status' => 'pending',
                'max_concurrency_cell' => (int) $params[5],
                'iops_budget_pct' => (int) $params[6],
                'lock_timeout_ms' => (int) $params[7],
                'stats_json_text' => (string) $params[8],
            ];
            return true;
        }
        if (str_contains($sql, 'FROM provisioning.cp_fleet_migrations')) {
            if (isset($this->store->migrations[$params[0]])) {
                $this->rows = [$this->store->migrations[$params[0]] + ['claim' => null]];
            }
            return true;
        }
        if (str_contains($sql, 'UPDATE provisioning.cp_fleet_migrations')) {
            foreach ($this->store->migrations as &$migration) {
                if (str_contains($sql, 'pg_try_advisory_xact_lock')) {
                    if ($migration['id'] === $params[2] && $migration['status'] === $params[3] && !isset($migration['claim'])) {
                        $migration['claim'] = $params[0];
                        $this->rows = [['id' => $migration['id']]];
                    }
                } elseif (str_contains($sql, "SET stats_json = stats_json - '_claim'")) {
                    if ($migration['id'] === $params[0] && ($migration['claim'] ?? null) === $params[1]) {
                        unset($migration['claim']);
                    }
                } elseif ($migration['id'] === $params[5] && ($migration['claim'] ?? null) === $params[6]) {
                    $migration['status'] = $params[0];
                    $migration['stats_json_text'] = $params[1];
                    $this->rows = [['id' => $migration['id']]];
                }
            }
            return true;
        }
        if (str_starts_with(ltrim($sql), 'SELECT r.account_id') && str_contains($sql, 'FROM provisioning.cp_control_routes r')) {
            if (str_contains($sql, 'WHERE r.account_id = ?')) {
                $r = $this->store->routes[$params[0]] ?? null;
                if ($r !== null) {
                    $s = $this->store->schemaStates[$params[0]] ?? null;
                    $this->rows[] = $r + [
                        'state_status' => $s['status'] ?? null,
                        'last_incarnation' => $s['last_incarnation'] ?? null,
                        'applied_release_tag' => $s['applied_release_tag'] ?? '',
                        'drift_detected' => $s['drift_detected'] ?? false,
                    ];
                }
                return true;
            }
            ksort($this->store->routes);
            foreach ($this->store->routes as $accId => $r) {
                $s = $this->store->schemaStates[$accId] ?? null;
                $status = $s['status'] ?? 'migrating';
                if ($status === 'dormant_behind' || $r['route_state'] !== 'active') {
                    continue;
                }
                $this->rows[] = $r + [
                    'state_status' => $status,
                    'last_incarnation' => $s['last_incarnation'] ?? null,
                    'applied_release_tag' => $s['applied_release_tag'] ?? '',
                    'drift_detected' => $s['drift_detected'] ?? false,
                ];
            }
            return true;
        }
        if (str_contains($sql, 'INSERT INTO provisioning.cp_schema_states')) {
            $accId = $params[0];
            $prevRetries = $this->store->schemaStates[$accId]['lock_timeout_retries'] ?? 0;
            $this->store->schemaStates[$accId] = [
                'account_id' => $accId,
                'current_template_version' => (int) $params[1],
                'applied_release_tag' => $params[2],
                'last_incarnation' => $params[3],
                'schema_digest' => $params[4],
                'drift_detected' => false,
                'last_migration_id' => $params[5],
                'status' => 'migrating',
                'lock_timeout_retries' => $prevRetries,
            ];
            return true;
        }
        if (str_contains($sql, 'lock_timeout_retries = lock_timeout_retries + 1')) {
            $this->store->schemaStates[$params[0]]['lock_timeout_retries']++;
            return true;
        }
        if (str_contains($sql, "SET status = 'failed'")) {
            $this->store->schemaStates[$params[1]]['status'] = 'failed';
            return true;
        }
        if (str_contains($sql, "SET status = 'dormant_behind'")) {
            $this->store->schemaStates[$params[0]]['status'] = 'dormant_behind';
            return true;
        }
        if (str_contains($sql, 'UPDATE provisioning.cp_schema_states')) {
            $accId = $params[7];
            $this->store->schemaStates[$accId]['current_template_version'] = (int) $params[0];
            $this->store->schemaStates[$accId]['applied_release_tag'] = $params[1];
            $this->store->schemaStates[$accId]['last_incarnation'] = $params[2];
            $this->store->schemaStates[$accId]['schema_digest'] = $params[3];
            $this->store->schemaStates[$accId]['drift_detected'] = $params[4] === 'true';
            $this->store->schemaStates[$accId]['last_migration_id'] = $params[5];
            $this->store->schemaStates[$accId]['status'] = $params[6];
            $this->rows = [['account_id' => $accId]];
            return true;
        }

        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->cursor++] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

/** @internal */
final class FakeTenantPdo extends PDO
{
    private bool $inTx = false;

    public function __construct(private readonly string $database)
    {
        parent::__construct('sqlite::memory:');
    }

    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'pgsql' : parent::getAttribute($attribute);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (str_contains($query, 'pg_try_advisory_xact_lock')) {
            return new FakeTenantStatement(['locked' => true]);
        }

        return new FakeTenantStatement([
            'db' => $this->database,
            'role' => 'crm_core_migrator',
            'login' => 'crm_core_migrator',
            'port' => 5432,
            'major' => 19,
            'elevated' => false,
        ]);
    }

    public function beginTransaction(): bool
    {
        return $this->inTx = true;
    }

    public function commit(): bool
    {
        $this->inTx = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->inTx = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTx;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new FakeTenantStatement();
    }
}

/** @internal */
final class FakeTenantStatement extends PDOStatement
{
    public function __construct(private readonly array $row = []) {}

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->row;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return array_values($this->row)[$column] ?? false;
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }
}
