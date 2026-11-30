<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Testing\UnsafeDatabaseTargetException;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;

/**
 * Safely deprovisions a simulated tenant account after enforcing ALL conjunctive safety factors:
 * 1) APP_ENV === 'testing' AND allowlisted DB_HOST (FLEXCRM_TEST_ALLOWED_DB_HOSTS)
 * 2) Strict FLEXCRM_TEST_RUN_ID matching DB name ^acc_[0-9a-f]{16}_sim_<run>$
 * 3) pg_shdescription comment flexcrm-test-run:<run>:kind=account:pid=<pid>
 * 4) Explicit --confirm-db=<exact_db_name> AND cp_accounts.is_sim_resource === true
 *
 * Any violation throws UnsafeDatabaseTargetException (EXIT_CODE = 99) BEFORE destructive SQL.
 */
final class ProvisionSimTeardown
{
    public function __construct(
        private readonly string $rootPath,
    ) {}

    /**
     * Tear down one simulated account DB after passing every conjunctive guard factor.
     *
     * @return array<string, mixed>
     */
    public function teardown(string $accountId, ?string $confirmDb): array
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $accountId) !== 1) {
            throw new UnsafeDatabaseTargetException(sprintf('Refusing teardown: invalid UUIDv7 account_id "%s".', $accountId));
        }

        $dbUser = getenv('DB_USERNAME');
        if (!is_string($dbUser) || trim($dbUser) === '' || trim($dbUser) === 'postgres') {
            throw new UnsafeDatabaseTargetException('Refusing teardown: DB_USERNAME must be explicitly set and never default to "postgres".');
        }

        $host = DirectPdoRlsProbe::envOr('DB_HOST', '127.0.0.1');
        $port = DirectPdoRlsProbe::envOr('DB_PORT', '5432');
        $guardConfig = TestGuardConfig::forPrefix('flexcrm');
        $guardConfig->assertEnvironmentAndHost($host);
        $runId = $guardConfig->runId();

        if (!is_string($confirmDb) || trim($confirmDb) === '') {
            throw new UnsafeDatabaseTargetException('Refusing teardown: --confirm-db=<exact_db_name> is required.');
        }

        // Factor 2 & confirmation format fail closed BEFORE any destructive SQL or catalog drop.
        $guardConfig->kind($confirmDb, $runId);
        TestResourceGuard::assertConfirmed($confirmDb, $confirmDb);

        $app = $this->bootControlPlane();
        $cpDb = $app->make('db')->connection('control_plane');

        $account = $cpDb->table('provisioning.cp_accounts as a')
            ->leftJoin('provisioning.tenant_pg_resources as r', 'r.account_id', '=', 'a.id')
            ->leftJoin('provisioning.cp_provisioning_sagas as s', 's.account_id', '=', 'a.id')
            ->where('a.id', $accountId)
            ->first([
                'a.id',
                'a.is_sim_resource',
                'a.status',
                'r.database_name as resource_db_name',
                's.database_name as saga_db_name',
            ]);

        if ($account === null) {
            throw new UnsafeDatabaseTargetException(sprintf('Refusing teardown: account "%s" not found in provisioning.cp_accounts.', $accountId));
        }
        if (!in_array($account->is_sim_resource, [true, 1, '1', 't', 'true'], true)) {
            throw new UnsafeDatabaseTargetException(sprintf('Refusing teardown: account "%s" has is_sim_resource=false.', $accountId));
        }

        $dbName = (string) ($account->resource_db_name ?: $account->saga_db_name ?: '');
        if ($dbName === '') {
            throw new UnsafeDatabaseTargetException(sprintf('Refusing teardown: account "%s" has no resolved database_name.', $accountId));
        }

        TestResourceGuard::assertConfirmed($dbName, $confirmDb);

        $maintUser = getenv('TEST_PGUSERNAME') ?: trim($dbUser);
        if ($maintUser === 'postgres') {
            throw new UnsafeDatabaseTargetException('Refusing teardown: TEST_PGUSERNAME must not default to "postgres".');
        }
        $maintPass = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');
        $maintDb = DirectPdoRlsProbe::envOr('TEST_PGMAINTENANCE_DB', DirectPdoRlsProbe::envOr('DB_DATABASE', ''));
        if ($maintDb === '') {
            throw new UnsafeDatabaseTargetException('Refusing teardown: TEST_PGMAINTENANCE_DB or DB_DATABASE must be set.');
        }

        $admin = new PostgresAdmin($host, $port, $maintDb, $maintUser, $maintPass);
        $provisioner = new GuardedPostgresProvisioner($guardConfig, $admin->catalog(), host: $host);

        // Validates 4-factor TestResourceGuard (APP_ENV, allowed hosts, regex+runId, pg_shdescription) and drops DB.
        $provisioner->drop($dbName, $confirmDb);

        $cpDb->transaction(static function () use ($cpDb, $accountId): void {
            $cpDb->table('provisioning.cp_accounts')
                ->where('id', $accountId)
                ->where('is_sim_resource', true)
                ->update([
                    'status' => 'deleted',
                    'deleted_at' => $cpDb->raw('pg_catalog.clock_timestamp()'),
                    'updated_at' => $cpDb->raw('pg_catalog.clock_timestamp()'),
                ]);

            $cpDb->table('provisioning.cp_control_routes')
                ->where('account_id', $accountId)
                ->update(['route_state' => 'archived']);

            $cpDb->table('provisioning.tenant_pg_resources')
                ->where('account_id', $accountId)
                ->update(['status' => 'dropped']);
        });

        return [
            'ok' => true,
            'account_id' => $accountId,
            'db_name' => $dbName,
            'dropped' => true,
            'guard_verified' => true,
        ];
    }

    private function bootControlPlane(): Application
    {
        $app = require $this->rootPath.'/apps/control-plane/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        TenantDatabaseCloner::registerWorker($app);

        return $app;
    }
}
