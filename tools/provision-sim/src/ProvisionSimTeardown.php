<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Testing\TestRunJournal;
use FlexChassis\Testing\UnsafeDatabaseTargetException;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use PDO;
use RuntimeException;

final class ProvisionSimTeardown
{
    public function __construct(private readonly string $rootPath) {}

    /** @return array<string, mixed> */
    public function teardown(string $accountId, ?string $confirmDb): array
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $guard->assertEnvironmentAndHost(DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1'));
        self::assertAccountTarget($guard, $confirmDb);
        if (DirectPdoRlsProbe::envOr('DB_USERNAME', 'postgres') === 'postgres') {
            throw new UnsafeDatabaseTargetException('Simulation requires an explicit non-default control-plane role.');
        }
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $accountId) !== 1) {
            throw new UnsafeDatabaseTargetException('Refusing teardown: invalid account ID.');
        }

        $app = self::bootControlPlane($this->rootPath);
        $cpDb = $app->make('db')->connection('control_plane');

        return self::dropAccount($app, $cpDb, $guard, $accountId, $confirmDb);
    }

    public static function bootControlPlane(string $rootPath): Application
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $url = getenv('DB_URL');
        if (is_string($url) && $url !== '') {
            $host = parse_url($url, PHP_URL_HOST);
            if (!is_string($host)) {
                throw new UnsafeDatabaseTargetException('DB_URL must identify an explicit PostgreSQL host.');
            }
            $guard->assertEnvironmentAndHost($host);
        }

        $autoload = $rootPath.'/apps/control-plane/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        $app = require $rootPath.'/apps/control-plane/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($guard): void {
            $guard->assertEnvironmentAndHost(self::controlPlaneHost($app));
        });
        $app->make(ConsoleKernel::class)->bootstrap();
        TenantDatabaseCloner::registerWorker($app);

        $db = $app->make('db')->connection('control_plane');
        $guard->assertEnvironmentAndHost(self::controlPlaneHost($app, $db));

        return $app;
    }

    private static function controlPlaneHost(Application $app, ?Connection $db = null): string
    {
        $config = $db?->getConfig() ?? $app->make('config')->get('database.connections.control_plane');
        if (!is_array($config) || ($config['driver'] ?? null) !== 'pgsql'
            || !is_string($config['host'] ?? null) || !empty($config['read']) || !empty($config['write'])
            || !empty($config['url']) || !in_array($config['username'] ?? null, ['cp_runtime', 'cp_worker'], true)) {
            throw new UnsafeDatabaseTargetException('Simulation requires one explicit PostgreSQL control-plane endpoint.');
        }

        return $config['host'];
    }

    public static function clusterHost(Application $app, Connection $cpDb, TestGuardConfig $guard, string $clusterId): string
    {
        $config = $app->make('config');
        $key = 'provisioning.clusters.'.$clusterId;
        if (!$config->has($key)) {
            // The CLI environment describes a single cluster. Multi-cluster catalogs need explicit routes.
            if ($cpDb->table('provisioning.tenant_pg_clusters')->count() !== 1) {
                throw new UnsafeDatabaseTargetException('Simulation requires explicit direct routes for a multi-cluster catalog.');
            }
            $host = DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1');
            $guard->assertEnvironmentAndHost($host);
            if (DirectPdoRlsProbe::envOr('DB_PORT', '5432') !== '5432') {
                throw new UnsafeDatabaseTargetException('The provisioning cloner uses direct PostgreSQL port 5432.');
            }
            $maintUser = DirectPdoRlsProbe::requireEnv('TEST_PGUSERNAME', 'DB_USERNAME');
            $maintPass = self::fallbackPassword();
            $config->set($key, [
                'direct_host' => $host,
                'sslmode' => DirectPdoRlsProbe::envOr('DB_SSLMODE', 'disable'),
                'direct_dsn_ref' => DirectPdoRlsProbe::envOr('TENANT_PG_DIRECT_DSN_REF', 'sim:direct'),
                'pooler_dsn_ref' => DirectPdoRlsProbe::envOr('TENANT_PG_POOLER_DSN_REF', 'sim:pooler'),
                'management' => [
                    'username' => $maintUser,
                    'password' => DirectPdoRlsProbe::resolveRolePassword($maintUser, $maintPass),
                    'database' => DirectPdoRlsProbe::requireEnv('TEST_PGMAINTENANCE_DB', 'DB_DATABASE'),
                ],
                'maintenance' => [
                    'username' => 'crm_core_maintenance',
                    'password' => DirectPdoRlsProbe::resolveRolePassword('crm_core_maintenance', $maintPass),
                ],
                'runtime' => [
                    'username' => 'crm_core_runtime',
                    'password' => DirectPdoRlsProbe::resolveRolePassword('crm_core_runtime', $maintPass),
                ],
            ]);
        }

        $host = $config->get($key.'.direct_host');
        $username = $config->get($key.'.management.username');
        if (!is_string($host) || !is_string($username) || $username === '' || $username === 'postgres') {
            throw new UnsafeDatabaseTargetException('Simulation requires explicit non-default cluster administration settings.');
        }
        $guard->assertEnvironmentAndHost($host);

        return $host;
    }

    public static function fallbackPassword(): string
    {
        $password = getenv('TEST_PGPASSWORD');

        return $password !== false ? $password : (string) getenv('DB_PASSWORD');
    }

    public static function account(Connection $db, string $accountId): object
    {
        $account = $db->table('provisioning.cp_accounts as a')->useWritePdo()
            ->join('provisioning.tenant_pg_resources as r', 'r.resource_ref', '=', 'a.tenant_resource_ref')
            ->join('provisioning.cp_provisioning_sagas as s', 's.resource_ref', '=', 'r.resource_ref')
            ->join('provisioning.cp_control_routes as route', 'route.account_id', '=', 'a.id')
            ->where('a.id', $accountId)->where('a.is_sim_resource', true)
            ->where('r.resource_ref', 'account:'.$accountId)
            ->whereColumn('s.account_id', 'a.id')->where('s.state', 'COMPLETED')
            ->whereColumn('s.database_name', 'r.database_name')
            ->whereColumn('s.cluster_id', 'r.cluster_id')
            ->whereColumn('route.database_name', 'r.database_name')
            ->whereColumn('route.cluster_id', 'r.cluster_id')
            ->whereColumn('route.incarnation', 'r.incarnation')
            ->whereColumn('route.route_revision', 'r.route_revision')
            ->whereColumn('route.recovery_generation', 'r.recovery_generation')
            ->first(['r.*', 'a.id as account_id', 'a.owner_identity_id', 'a.status as account_status',
                'a.org_mode', 's.id as saga_id', 's.payload_json', 'route.route_state']);
        if ($account === null) {
            throw new UnsafeDatabaseTargetException('No matching simulation account, saga, resource and route.');
        }

        $account->saga = json_decode($account->payload_json, true, flags: JSON_THROW_ON_ERROR);
        $receipt = $account->saga['receipt'] ?? [];
        if (($receipt['account_id'] ?? null) !== $accountId || ($receipt['db_name'] ?? null) !== $account->database_name
            || ($receipt['cluster_id'] ?? null) !== $account->cluster_id || ($receipt['incarnation'] ?? null) !== $account->incarnation
            || ($receipt['recovery_generation'] ?? null) !== $account->recovery_generation) {
            throw new UnsafeDatabaseTargetException('The completed saga receipt disagrees with the account route.');
        }

        return $account;
    }

    public static function assertAccountTarget(TestGuardConfig $guard, ?string $database): void
    {
        if ($database === null || $guard->kind($database, $guard->runId()) !== 'account') {
            throw new UnsafeDatabaseTargetException('An exact simulation account database name is required.');
        }
    }

    public static function assertPhysicalCluster(TenantDatabaseCloner $cloner, PDO $management, object $account): void
    {
        if ($cloner->systemIdentifier($management) !== ($account->saga['cluster_system_id'] ?? null)) {
            throw new UnsafeDatabaseTargetException('Simulation account belongs to a different PostgreSQL cluster.');
        }
    }

    public static function dropAccount(
        Application $app, Connection $cpDb, TestGuardConfig $guard, string $accountId, string $confirmDb,
    ): array {
        self::assertAccountTarget($guard, $confirmDb);
        $account = self::account($cpDb, $accountId);
        TestResourceGuard::assertConfirmed($account->database_name, $confirmDb);
        $host = self::clusterHost($app, $cpDb, $guard, $account->cluster_id);
        $cloner = $app->make(TenantDatabaseCloner::class);
        $management = $cloner->management($account->cluster_id);
        self::assertPhysicalCluster($cloner, $management, $account);
        $catalog = new PostgresCatalog($host, static fn (): PDO => $management);
        $database = $account->database_name;
        $oid = $account->saga['database_oid'] ?? null;
        if (!is_string($oid) || preg_match('/\A[1-9][0-9]*\z/', $oid) !== 1) {
            throw new UnsafeDatabaseTargetException('No physical database OID was recorded by provisioning.');
        }

        $live = $catalog->ownership($database);
        if ($live !== null) {
            $entry = (new TestResourceGuard($guard, $catalog))->assertOwnedDestructiveTarget($database);
            if ($entry['kind'] !== 'account' || (string) $entry['oid'] !== $oid) {
                throw new UnsafeDatabaseTargetException('Physical account database identity does not match the saga.');
            }
        }

        $intent = $oid.':'.$account->incarnation;
        $cpDb->transaction(static function () use ($cpDb, $account, $live, $intent): void {
            [$locked, $payload, $route] = self::lockAccount($cpDb, $account);
            if (($payload['simulation_teardown'] ?? null) === $intent && $route->route_state === 'archived'
                && (($locked->status === 'deleted' && $locked->capacity_released && $live === null)
                    || ($locked->status === 'deleting' && !$locked->capacity_released))) {
                return;
            }
            if ($live === null || $locked->status !== 'active' || $locked->capacity_released
                || $locked->account_status !== 'active' || $route->route_state !== 'active' || isset($payload['simulation_teardown'])) {
                throw new UnsafeDatabaseTargetException('No verified active simulation account or prior teardown intent.');
            }

            $cpDb->table('provisioning.cp_control_routes')->where('account_id', $account->account_id)
                ->update(['route_state' => 'archived', 'updated_at' => $cpDb->raw('pg_catalog.now()')]);
            $cpDb->table('provisioning.tenant_pg_resources')->where('id', $locked->id)->update(['status' => 'deleting']);
            $payload['simulation_teardown'] = $intent;
            $cpDb->table('provisioning.cp_provisioning_sagas')->where('id', $account->saga_id)
                ->update(['payload_json' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        });

        if ($live !== null) {
            $dropCatalog = new PostgresCatalog($host, static function () use ($catalog, $management, $database, $oid): PDO {
                $current = $catalog->ownership($database);
                if ($current !== null && (string) $current['oid'] !== $oid) {
                    throw new UnsafeDatabaseTargetException('The account database was replaced during teardown.');
                }
                return $management;
            });
            $provisioner = new GuardedPostgresProvisioner($guard, $dropCatalog, new TestRunJournal($guard));
            try {
                $provisioner->drop($database, $confirmDb);
            } catch (UnsafeDatabaseTargetException $failure) {
                // Another guarded teardown may have completed the physical drop.
                if ($catalog->ownership($database) !== null) {
                    throw $failure;
                }
            }
        }

        $cpDb->transaction(static function () use ($cpDb, $account, $intent): void {
            [$locked, $payload, $route] = self::lockAccount($cpDb, $account);
            if (($payload['simulation_teardown'] ?? null) !== $intent || $route->route_state !== 'archived') {
                throw new UnsafeDatabaseTargetException('Simulation teardown intent changed before catalog cleanup.');
            }
            if ($locked->status === 'deleted' && $locked->capacity_released) {
                return;
            }
            if ($locked->status !== 'deleting' || $locked->capacity_released
                || $cpDb->table('provisioning.tenant_pg_clusters')->where('id', $locked->cluster_id)
                    ->where('database_count', '>', 0)->decrement('database_count') !== 1) {
                throw new RuntimeException('Simulation capacity release could not be accounted for.');
            }
            $cpDb->table('provisioning.tenant_pg_resources')->where('id', $locked->id)
                ->update(['status' => 'deleted', 'capacity_released' => true, 'deleted_at' => $cpDb->raw('pg_catalog.now()')]);
            $cpDb->table('provisioning.cp_accounts')->where('id', $account->account_id)
                ->update(['status' => 'deleted', 'deleted_at' => $cpDb->raw('pg_catalog.now()'), 'updated_at' => $cpDb->raw('pg_catalog.now()')]);
        });

        return ['ok' => true, 'account_id' => $accountId, 'db_name' => $database, 'dropped' => true, 'guard_verified' => true];
    }

    private static function lockAccount(Connection $db, object $account): array
    {
        // Fence account flag changes and concurrent catalog cleanup in a consistent lock order.
        $sim = $db->table('provisioning.cp_accounts')->where('id', $account->account_id)
            ->where('tenant_resource_ref', $account->resource_ref)->where('is_sim_resource', true)->lockForUpdate()->first(['id', 'status']);
        $resource = $db->table('provisioning.tenant_pg_resources')->where('id', $account->id)
            ->where('incarnation', $account->incarnation)->where('cluster_id', $account->cluster_id)
            ->where('database_name', $account->database_name)->lockForUpdate()->first();
        $route = $db->table('provisioning.cp_control_routes')->where('account_id', $account->account_id)
            ->where('incarnation', $account->incarnation)->where('route_revision', $account->route_revision)
            ->where('recovery_generation', $account->recovery_generation)->where('cluster_id', $account->cluster_id)
            ->where('database_name', $account->database_name)->lockForUpdate()->first(['route_state']);
        $saga = $db->table('provisioning.cp_provisioning_sagas')->where('id', $account->saga_id)
            ->where('state', 'COMPLETED')->lockForUpdate()->first(['payload_json']);
        if ($sim === null || $resource === null || $route === null || $saga === null) {
            throw new UnsafeDatabaseTargetException('Simulation target changed before teardown.');
        }
        $resource->account_status = $sim->status;
        $payload = json_decode($saga->payload_json, true, flags: JSON_THROW_ON_ERROR);
        if (($payload['database_oid'] ?? null) !== ($account->saga['database_oid'] ?? null)
            || ($payload['cluster_system_id'] ?? null) !== ($account->saga['cluster_system_id'] ?? null)) {
            throw new UnsafeDatabaseTargetException('The provisioning database identity changed before teardown.');
        }

        return [$resource, $payload, $route];
    }
}
