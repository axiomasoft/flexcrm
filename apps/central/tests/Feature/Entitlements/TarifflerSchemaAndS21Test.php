<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TarifflerSchemaAndS21Test extends TestCase
{
    public function test_schema_is_host_owned_and_keeps_vendor_migrations_unregistered(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $db] = $fixture->boot();
            self::assertFalse($app['config']->get('tariffler.migrations.auto_load_migrations'));
            self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
            self::assertInstanceOf(
                $app['config']->get('tariffler.authority.verifier'),
                $app->make(\Tariffler\Core\Contracts\AuthorityVerifier::class),
            );
            foreach ($app->make(Migrator::class)->paths() as $registered) {
                self::assertDoesNotMatchRegularExpression('~(?:^|/)(?:vendor/axiomasoft|\.private[^/]*)(?:/|$)~', $registered);
            }

            $tables = $db->table('information_schema.tables')->where('table_schema', 'entitlements')
                ->where('table_type', 'BASE TABLE')->pluck('table_name')->all();
            self::assertEqualsCanonicalizing([
                'trf_spaces', 'trf_commands', 'trf_authority_heads', 'trf_plans', 'trf_features',
                'trf_plan_versions', 'trf_plan_terms', 'trf_assignments', 'trf_assignment_revisions', 'trf_overrides',
                'trf_meters', 'trf_pools', 'trf_pool_bindings', 'trf_consents', 'trf_pool_balances', 'trf_grants',
                'trf_binding_windows', 'trf_consent_windows', 'trf_movements', 'trf_decision_snapshots', 'trf_reservations',
                'trf_reservation_parts', 'trf_stream_windows', 'trf_window_work', 'trf_usage_revisions',
                'trf_usage_allocations', 'trf_resolutions', 'trf_window_sources', 'trf_source_inputs',
                'trf_source_attestations', 'trf_outbox_sequences', 'trf_outbox', 'trf_window_manifests',
                'trf_seat_allocations', 'trf_gauge_samples', 'trf_window_series', 'trf_coverages',
                'trf_pool_binding_pools', 'trf_capacity_allocations',
                'cp_signing_keys', 'cp_entitlement_epoch_heads', 'cp_entitlement_snapshots', 'trf_grant_freezes',
                'cp_vertical_catalog', 'cp_entitlement_outbox',
            ], $tables);
            self::assertSame(0, $db->scalar(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_class AS c
                JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
                SQL));
            self::assertSame('uuid', $db->table('information_schema.columns')->where('table_schema', 'entitlements')
                ->where('table_name', 'trf_spaces')->where('column_name', 'id')->value('data_type'));
            self::assertSame(0, $db->scalar(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_constraint AS c
                JOIN pg_catalog.pg_class AS src ON src.oid = c.conrelid
                JOIN pg_catalog.pg_class AS dst ON dst.oid = c.confrelid
                WHERE c.contype = 'f' AND src.relnamespace <> dst.relnamespace
                SQL));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_table_privilege('cp_runtime', 'entitlements.trf_authority_heads', 'UPDATE')"));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_table_privilege('cp_worker', 'entitlements.trf_authority_heads', 'INSERT')"));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_function_privilege('cp_runtime', 'entitlements.trf_ref_key(jsonb)', 'EXECUTE')"));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_schema_privilege('cp_worker', 'entitlements', 'CREATE')"));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    public function test_unit_explicit_module_boot_binds_the_host_spis_with_s21_enabled(): void
    {
        try {
            $app = EntitlementsDatabaseFixture::application();
            self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
            self::assertInstanceOf(
                $app['config']->get('tariffler.authority.verifier'),
                $app->make(\Tariffler\Core\Contracts\AuthorityVerifier::class),
            );
            self::assertInstanceOf(
                \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport::class,
                $app->make(\Tariffler\Quotas\Contracts\BillingRouteSupport::class),
            );
            self::assertInstanceOf(
                \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence::class,
                $app->make(\Tariffler\Quotas\Contracts\DeliveryEvidence::class),
            );
            self::assertInstanceOf(
                \FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder::class,
                $app->make(\FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder::class),
            );
            self::assertSame([], $app->make(Migrator::class)->paths());
        } finally {
            HandleExceptions::flushState($this);
        }
    }

    public function test_tariffler_configuration_can_be_cached(): void
    {
        $key = 'APP_CONFIG_CACHE';
        $prior = getenv($key);
        $priorEnv = $_ENV[$key] ?? null;
        $priorServer = $_SERVER[$key] ?? null;
        $file = tempnam(sys_get_temp_dir(), 'p31-config-');
        self::assertIsString($file);
        unlink($file);
        putenv($key.'='.$file);
        $_ENV[$key] = $_SERVER[$key] = $file;
        try {
            $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $kernel = $app->make(Kernel::class);
            self::assertSame(0, $kernel->call('config:cache'), $kernel->output());
            $cached = require $file;
            self::assertSame('control_plane', $cached['tariffler']['connection']);
            self::assertSame('entitlements', $cached['tariffler']['schema']);
            self::assertFalse($cached['tariffler']['migrations']['auto_load_migrations']);
            self::assertFalse($cached['packman']['schema']['auto_load_migrations']);
            $cachedApp = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $cachedApp->make(Kernel::class)->bootstrap();
            self::assertTrue($cachedApp->configurationIsCached());
            self::assertFalse($cachedApp['config']->get('packman.schema.auto_load_migrations'));
        } finally {
            HandleExceptions::flushState($this);
            if (is_file($file)) {
                unlink($file);
            }
            putenv($prior === false ? $key : $key.'='.$prior);
            if ($priorEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $priorEnv;
            }
            if ($priorServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $priorServer;
            }
        }
    }
}

final class EntitlementsDatabaseFixture
{
    private ?GuardedPostgresProvisioner $provisioner = null;
    private ?string $database = null;
    private ?DatabaseManager $manager = null;

    /** @return array{Application, \Illuminate\Database\PostgresConnection} */
    public function boot(): array
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $guard->assertEnvironmentAndHost($host);
        $user = self::env('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $admin = (new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'), $user, $password))->catalog();
        $name = 'flexcrm_test_'.$guard->runId().'_cp';
        $this->provisioner = new GuardedPostgresProvisioner($guard, $admin, new TestRunJournal($guard));
        $this->provisioner->create($name);
        $this->database = $name;
        $dbAdmin = (new PostgresAdmin($host, $port, $name, $user, $password))->catalog()->pdo();
        $dbAdmin->exec('ALTER DATABASE "'.$name.'" OWNER TO cp_owner');
        $dbAdmin->exec('CREATE SCHEMA integration AUTHORIZATION cp_owner');
        $dbAdmin->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');
        $dbAdmin->exec('CREATE SCHEMA provisioning AUTHORIZATION cp_owner');
        $dbAdmin->exec('GRANT USAGE, CREATE ON SCHEMA provisioning TO cp_migrator');

        $app = self::application();
        foreach (['pgsql' => 'cp_runtime', 'control_plane' => 'cp_migrator', 'central' => 'cp_worker', 'p31_maintenance' => 'cp_maintenance'] as $key => $role) {
            $base = $key === 'control_plane' ? $key : 'central';
            $app['config']->set('database.connections.'.$key, array_replace(
                $app['config']->get('database.connections.'.$base),
                [
                    'url' => null, 'host' => $host, 'port' => $port, 'database' => $name,
                    'username' => $role, 'password' => self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role)),
                ],
            ));
        }
        $this->manager = $app->make(DatabaseManager::class);
        $migrator = $app->make(Migrator::class);
        $migrator->setConnection('control_plane');
        $migrator->getRepository()->createRepository();
        $paths = glob($app->databasePath('migrations/2026_01_01_00001*_create_control_plane_entitlements_*'));
        TestCase::assertIsArray($paths);
        TestCase::assertCount(2, $migrator->run($paths));
        TestCase::assertSame('control_plane', $app['config']->get('tariffler.connection'));
        $db = $this->manager->connection('central');
        TestCase::assertSame($name, $db->scalar('SELECT pg_catalog.current_database()', [], false));
        TestCase::assertSame('cp_worker', $db->scalar('SELECT session_user', [], false));
        TestCase::assertSame('cp_worker', $db->scalar('SELECT current_user', [], false));

        return [$app, $db];
    }

    public static function application(): Application
    {
        $cell = dirname(__DIR__, 3);
        require_once dirname($cell, 2).'/modules/central/Entitlements/src/Infrastructure/EntitlementsServiceProvider.php';
        $app = require $cell.'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static fn (Application $app) => $app->register(EntitlementsServiceProvider::class));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function close(): void
    {
        if ($this->manager !== null) {
            foreach (array_keys($this->manager->getConnections()) as $connection) {
                $this->manager->purge($connection);
            }
        }
        if ($this->database !== null) {
            $this->provisioner?->drop($this->database, $this->database);
        }
    }

    private static function env(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException('Missing acceptance environment variable '.$key.'.');
        }

        return $value;
    }
}
