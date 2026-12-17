<?php

declare(strict_types=1);

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgCompanyReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Models\OrgDepartmentReference;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Vaulter\Contracts\Tenancy\HostTenantResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Drive\Tenancy\TenancyBoundary;

return static function (Closure $inspect): void {
    $root = dirname(__DIR__, 4);
    require_once $root.'/packages/runtime/src/bootstrap.php';
    $guard = TestGuardConfig::forPrefix('flexcrm');
    $host = getenv('TEST_PGHOST');
    $guard->assertEnvironmentAndHost($host);
    $port = getenv('TEST_PGPORT');
    $user = getenv('TEST_PGUSERNAME');
    $password = getenv('TEST_PGPASSWORD') ?: '';
    $catalog = (new PostgresAdmin($host, $port, getenv('TEST_PGMAINTENANCE_DB'), $user, $password))->catalog();
    $provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
    $database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$guard->runId();
    $previous = Container::getInstance();
    $morphs = Relation::morphMap();
    $requiredMorphs = Relation::requiresMorphMap();
    $provisioner->create($database, 'flexcrm_test_'.$guard->runId().'_tpl_v1');
    try {
        $admin = new PDO("pgsql:host=$host;port=$port;dbname=$database", $user, $password);
        $admin->exec('GRANT CONNECT ON DATABASE "'.$database.'" TO office_files_worker');
        $admin = null;
        $app = require $root.'/apps/files/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('database.connections.pgsql', [
            'host' => $host, 'port' => $port, 'database' => $database, 'username' => 'office_files_worker',
            'password' => getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_WORKER'), 'url' => null,
        ] + $app['config']->get('database.connections.pgsql'));
        $app['db']->purge('pgsql');
        $db = $app['db']->connection('pgsql');
        $binding = new TenantBindingExpectation(getenv('FLEXCRM_DB_ACCOUNT_BINDING_REF'),
            getenv('FLEXCRM_DB_ACCOUNT_INCARNATION'), getenv('FLEXCRM_DB_ACCOUNT_RECOVERY_GENERATION'));
        $account = substr($binding->resourceRef, strlen('account:'));
        $actor = UuidV7::generate();
        $companies = [UuidV7::generate(), UuidV7::generate()];
        $scopes = [];
        $owners = [];
        foreach ($companies as $company) {
            $scope = new ScopeContext(gucPrefix: 'flexcrm', accountId: $account, incarnation: $binding->incarnation,
                scopeId: $company, scopeMode: ScopeMode::Scoped, visibleScopeIds: [$company],
                actorId: $actor, activeRoleId: UuidV7::generate(), searchPath: SchemaSearchPath::from(['files', 'ext']),
                scopeGucNoun: 'company', binding: $binding);
            $scopes[] = $scope;
            $owners[] = $app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static function (Connection $tx) use ($company) {
                $tx->table('files.ref_org_companies')->insert(['id' => $company, 'company_id' => $company, 'synced_at' => now()]);

                return OrgCompanyReference::query()->findOrFail($company);
            });
        }

        $failure = new RuntimeException('Deliberate interruption of job A.');
        foreach ($scopes as $index => $scope) {
            $resolver = $app->make(TenantResolver::class);
            $boundary = $app->make(TenancyBoundary::class);
            $department = UuidV7::generate();
            try {
                $app->make(OfficeFilesTransactionContext::class)->run($db, $scope, static function (Connection $tx) use (
                    $scope, $resolver, $boundary, $index, $owners, $department, $inspect, $failure,
                ): void {
                    $company = $scope->scopeId;
                    if ($scope->accountId === $company || $tx->scalar("SELECT current_setting('vaulter.tenant_id')", [], false) !== $company
                        || $tx->scalar("SELECT current_setting('flexcrm.active_role_id')", [], false) !== $scope->activeRoleId
                        || OrgCompanyReference::query()->find($owners[1 - $index]->getKey()) !== null) {
                        throw new LogicException('Unexpected Files worker scope.');
                    }
                    $tx->table('files.ref_org_departments')->insert([
                        'company_id' => $company, 'id' => $department, 'path' => 'org', 'synced_at' => now(),
                    ]);
                    $removed = OrgDepartmentReference::query()->findOrFail($department);
                    $tx->table('files.ref_org_departments')->where('id', $department)->delete();
                    $inspect($resolver, $boundary, $company, $owners[$index], $owners[1 - $index], new OrgCompanyReference(), $removed);
                    if ($index === 0) {
                        throw $failure;
                    }
                });
            } catch (RuntimeException $exception) {
                if ($exception !== $failure || $index !== 0) {
                    throw $exception;
                }
            }
            if ($db->transactionLevel() !== 0) {
                throw new LogicException('A completed job retained an open transaction.');
            }
            if ($resolver instanceof HostTenantResolver) {
                try {
                    $resolver->current();
                    throw new LogicException('A host resolver must reject a completed job without a frame.');
                } catch (ScopeUnavailableException) {
                    // The host closed the frame before the next job.
                }
            } elseif ($resolver->current() !== null) {
                throw new LogicException('A completed job retained a tenant frame.');
            }
            foreach (['vaulter.tenant_id', 'flexcrm.company_id', 'flexcrm.active_role_id', 'flexcrm.actor_id'] as $guc) {
                if ($db->getPdo()->query("SELECT coalesce(current_setting('$guc', true), '')")->fetchColumn() !== '') {
                    throw new LogicException('A completed job retained a PostgreSQL setting.');
                }
            }
            $app->forgetScopedInstances();
        }
    } finally {
        $admin = null;
        if (isset($app)) {
            $app['db']->purge('pgsql');
            restore_error_handler();
            restore_exception_handler();
            Container::setInstance($previous);
            Relation::morphMap($morphs, false);
            Relation::requireMorphMap($requiredMorphs);
        }
        $provisioner->drop($database, $database);
    }
};
