<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Tests\Integration;

use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use RuntimeException;

final class AiMeteringPostgresFixture
{
    private ?GuardedPostgresProvisioner $provisioner = null;
    private ?DatabaseManager $connections = null;
    private ?string $database = null;

    /** @return array{Application, PostgresConnection} */
    public function boot(bool $expandFunding = true): array
    {
        $guard = new TestGuardConfig('flexcrm', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS', [
            'cp' => '/\Aflexcrm_test_(?<run>[0-9a-f]{8})_p71_[0-9a-f]{8}\z/',
        ]);
        $host = self::requireEnv('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($host);
        $port = self::requireEnv('TEST_PGPORT');
        $user = self::requireEnv('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $maintenance = self::requireEnv('TEST_PGMAINTENANCE_DB');
        $admin = (new PostgresAdmin($host, $port, $maintenance, $user, $password))->catalog();
        $name = 'flexcrm_test_'.$guard->runId().'_p71_'.bin2hex(random_bytes(4));
        $this->provisioner = new GuardedPostgresProvisioner($guard, $admin, new TestRunJournal($guard));
        $this->provisioner->create($name);
        $this->database = $name;

        $pdo = (new PostgresAdmin($host, $port, $name, $user, $password))->catalog()->pdo();
        $pdo->exec('ALTER DATABASE "'.$name.'" OWNER TO cp_owner');
        $pdo->exec('CREATE SCHEMA integration AUTHORIZATION cp_owner');
        $pdo->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');

        $app = require dirname(__DIR__, 5).'/apps/central/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $config = $app['config'];
        foreach (['control_plane' => 'cp_migrator', 'central' => 'cp_worker', 'p71_maintenance' => 'cp_maintenance'] as $connection => $role) {
            $base = $connection === 'control_plane' ? 'control_plane' : 'central';
            $config->set('database.connections.'.$connection, array_replace($config->get('database.connections.'.$base), [
                'url' => null, 'host' => $host, 'port' => $port, 'database' => $name,
                'username' => $role, 'password' => self::requireEnv('FLEXCRM_DB_PASSWORD_'.strtoupper($role)),
            ]));
        }
        // The first host migration creates provisioning. The fixture already owns integration.
        $config->set('database.migrations', 'integration.schema_migrations');
        $this->connections = $app->make(DatabaseManager::class);
        $migrator = $app->make(Migrator::class);
        $migrator->setConnection('control_plane');
        $migrator->getRepository()->createRepository();
        $migrations = [
            '2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php',
            '2026_01_01_000010_create_control_plane_entitlements_tariffler_tables.php',
            '2026_01_01_000011_create_control_plane_entitlements_host_tables.php',
            '2026_01_01_000012_wire_entitlement_snapshot_runtime.php',
            '2026_01_01_000013_allow_runtime_quota_wire_commands.php',
            '2026_07_01_000001_create_control_plane_ai_metering_tables.php',
        ];
        if ($expandFunding) {
            $migrations[] = '2026_12_17_000001_expand_entitlements_tariffler_funding_contract.php';
        }
        if (count($migrator->run(array_map(fn (string $name): string => $app->databasePath('migrations/'.$name), $migrations))) !== count($migrations)) {
            throw new RuntimeException('The metering test database could not run the host migrations.');
        }

        return [$app, $this->connections->connection('central')];
    }

    public function useWorkerConnection(Application $app): PostgresConnection
    {
        // Funding and binding upgrade tests need boot() to stop before the runtime lock grant.
        $path = $app->databasePath('migrations/2026_12_17_000002_allow_tariffler_binding_runtime_lock.php');
        if ($app->make(Migrator::class)->run([$path]) !== [$path]) {
            throw new RuntimeException('The metering test database could not enable runtime binding locks.');
        }

        $manager = $app->make(DatabaseManager::class);
        $config = $app['config'];
        $config->set('database.connections.p71_migrator', $config->get('database.connections.control_plane'));
        $config->set([
            'database.connections.control_plane.username' => 'cp_worker',
            'database.connections.control_plane.password' => self::requireEnv('FLEXCRM_DB_PASSWORD_CP_WORKER'),
        ]);
        $manager->purge('control_plane::direct');
        $manager->purge('control_plane');

        return $manager->connection('control_plane');
    }

    public function close(): void
    {
        if ($this->connections !== null) {
            foreach (array_keys($this->connections->getConnections()) as $name) {
                $this->connections->purge($name);
            }
        }
        if ($this->database !== null) {
            $this->provisioner?->drop($this->database, $this->database);
        }
    }

    private static function requireEnv(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException('Missing metering test environment variable '.$key.'.');
        }

        return $value;
    }
}
