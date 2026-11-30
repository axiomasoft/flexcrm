<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\AccessControl\Domain\DataScope;
use FlexCrm\Modules\AccessControl\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\OrgStructure\Domain\OrgIdentifier;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Tests\CrmCore\Tenancy\RuntimeTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Application;
use PDO;
use PDOException;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/Tenancy/SafeTenantRuntimeL1L2Test.php';

abstract class AccessPostgresTestCase extends RuntimeTestCase
{
    protected Application $app;
    protected Connection $admin;
    protected string $companyB;
    private string $database;
    private GuardedPostgresProvisioner $provisioner;
    private array $connection;
    private array $passwords;
    private bool $created = false;

    protected function startPostgres(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::liveValue('TEST_PGHOST');
        $guard->assertEnvironmentAndHost($host);
        $port = self::liveValue('TEST_PGPORT');
        $adminUser = self::liveValue('TEST_PGUSERNAME');
        $adminPassword = getenv('TEST_PGPASSWORD') ?: '';
        $this->database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$guard->runId();
        $this->connection = [
            'driver' => 'pgsql', 'host' => $host, 'port' => $port, 'database' => $this->database,
            'username' => $adminUser, 'password' => $adminPassword, 'sslmode' => 'prefer',
        ];
        $catalog = (new PostgresAdmin($host, $port, self::liveValue('TEST_PGMAINTENANCE_DB'), $adminUser, $adminPassword))->catalog();
        $this->provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
        $this->provisioner->create($this->database);
        $this->created = true;

        $pdo = $this->pdo($adminUser);
        self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
        foreach (ClusterRoleBootstrapper::loginRoleNames() as $role) {
            $this->passwords[$role] = self::liveValue('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        }
        (new ClusterRoleBootstrapper())->bootstrapClusterRoles($pdo, $this->passwords);
        $pdo->exec('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_runtime, crm_core_maintenance');
        $this->app = $this->bootRuntime(
            static fn (array $route): PDO => new PostgresConnector()->connect($route),
            routeOverrides: ['host' => $host, 'port' => (int) $port, 'database' => $this->database],
            password: $this->passwords['crm_core_runtime'],
        );
        $this->app['config']->set([
            'database.connections.tenant_direct' => $this->connection,
            'database.connections.tenant_bootstrap_admin' => $this->connection,
        ]);
        $migrator = $this->app->make('migrator');
        $migrator->setConnection('tenant_direct');
        $migrator->getRepository()->createRepository();
        $migrator->run([$this->app->databasePath('migrations')]);
        $this->admin = $this->app['db']->connection('tenant_bootstrap_admin');

        $this->companyB = UuidV7::generate();
        $root = OrgIdentifier::companyLabel(self::COMPANY);
        $branch = OrgIdentifier::companyLabel($this->companyB);
        $this->admin->table('org.org_companies')->insert([
            ['id' => self::COMPANY, 'label' => $root, 'path' => $root,
                'name' => 'Company A', 'kind' => 'holding_root', 'is_holding_root' => true, 'parent_company_id' => null],
            ['id' => $this->companyB, 'label' => $branch, 'path' => $root.'.'.$branch,
                'name' => 'Company B', 'kind' => 'legal_entity', 'is_holding_root' => false, 'parent_company_id' => self::COMPANY],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $this->disconnectApplication();
            if ($this->created) {
                $this->provisioner->drop($this->database, $this->database);
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function disconnectApplication(): void
    {
        if (isset($this->app)) {
            foreach ($this->app['db']->getConnections() as $connection) {
                $connection->disconnect();
            }
        }
    }

    protected function pdo(?string $login = null): PDO
    {
        $login ??= $this->connection['username'];
        $isAdmin = $login === $this->connection['username'];
        $password = $isAdmin ? $this->connection['password'] : $this->passwords[$login];
        $pdo = new PDO("pgsql:host={$this->connection['host']};port={$this->connection['port']};dbname={$this->database};connect_timeout=5",
            $login, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false, Pgsql::ATTR_DISABLE_PREPARES => true]);
        PostgresIdentity::verify($pdo, $this->database, $login, restricted: !$isAdmin);

        return $pdo;
    }

    protected function seedRoles(): void
    {
        self::assertInstanceOf(AccessControlServiceProvider::class, $this->app->getProvider(AccessControlServiceProvider::class));
        $this->app['db']->purge('tenant_direct');
        $this->app['config']->set('database.connections.tenant_direct', array_replace($this->connection, [
            'username' => 'crm_core_maintenance', 'password' => $this->passwords['crm_core_maintenance'],
            'tenant_binding' => ['protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres'],
        ]));
        try {
            $this->app->make(SystemRoleCatalogSeeder::class)->run();
        } finally {
            $this->app['db']->purge('tenant_direct');
            $this->app['config']->set('database.connections.tenant_direct', $this->connection);
        }
    }

    protected function beginScoped(PDO $pdo, ?string $company = null, string $mode = 'scoped', bool $repeatable = false): void
    {
        $company ??= self::COMPANY;
        $pdo->beginTransaction();
        if ($repeatable) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $pdo->exec("SET LOCAL statement_timeout = '12s'; SET LOCAL lock_timeout = '8s';");
        self::execute($pdo, <<<'SQL'
            SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                   pg_catalog.set_config('flexcrm.company_id', ?, true),
                   pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                   pg_catalog.set_config('flexcrm.company_mode', ?, true)
            SQL, [self::ACCOUNT, $company, '{'.$company.'}', $mode]);
    }

    protected static function execute(PDO $pdo, string $sql, array $params = []): \PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    protected static function expectSqlFailure(PDO $pdo, callable $write, string $sqlState, string $message): void
    {
        $pdo->exec('SAVEPOINT access_negative');
        try {
            $write();
            self::fail('The SQL statement was expected to fail.');
        } catch (PDOException $error) {
            self::assertSame($sqlState, $error->errorInfo[0] ?? $error->getCode());
            self::assertStringContainsString($message, $error->getMessage());
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT access_negative; RELEASE SAVEPOINT access_negative');
        }
    }

    protected function insertRole(PDO $pdo, string $company, string $scope = 'department'): string
    {
        return self::execute($pdo, <<<'SQL'
            INSERT INTO access.acc_roles (company_id, code, name, scope_ceiling)
            VALUES (?, ?, 'Custom role', ?) RETURNING id
            SQL, [$company, 'test_'.bin2hex(random_bytes(6)), $scope])->fetchColumn();
    }

    protected function insertAssignment(PDO $pdo, string $company, string $principal, string $role): string
    {
        return self::execute($pdo, <<<'SQL'
            INSERT INTO access.acc_user_role_assignments (company_id, principal_type, principal_id, role_id)
            VALUES (?, 'user', ?, ?) RETURNING id
            SQL, [$company, $principal, $role])->fetchColumn();
    }

    protected function insertSession(PDO $pdo, string $company, string $principal, string $role, string $assignment): string
    {
        return self::execute($pdo, <<<'SQL'
            INSERT INTO access.acc_active_role_sessions (session_key, channel, company_id, principal_type, principal_id, active_role_id, assignment_id)
            VALUES (?, 'web_session', ?, 'user', ?, ?, ?) RETURNING id
            SQL, [bin2hex(random_bytes(32)), $company, $principal, $role, $assignment])->fetchColumn();
    }
}

#[Group('pg-integration')]
final class AccessSchemaAndTriggersTest extends AccessPostgresTestCase
{
    private const array TABLES = [
        'acc_active_role_sessions', 'acc_epoch_fence', 'acc_node_ancestors', 'acc_quota_counters',
        'acc_resource_acls', 'acc_role_permissions', 'acc_roles', 'acc_user_role_assignments',
        'azg_audit_log', 'azg_panel_state', 'azg_permission_grants', 'azg_permissions', 'azg_role_grants',
        'azg_storage_state', 'azg_subject_revisions',
    ];

    public function test_host_tables_forced_rls_secdef_triggers_and_zero_vendor_migration_paths(): void
    {
        $this->startPostgres();
        $pdo = $this->admin->getPdo();
        $tables = $pdo->query(<<<'SQL'
            SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity, pg_catalog.pg_get_userbyid(c.relowner) AS owner
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'access' AND c.relkind = 'r' ORDER BY c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        self::assertSame(self::TABLES, array_keys($tables));
        foreach ($tables as $table) {
            self::assertSame(['relrowsecurity' => true, 'relforcerowsecurity' => true, 'owner' => 'crm_core_owner'], $table);
        }
        $triggers = $pdo->query(<<<'SQL'
            SELECT t.tgname, t.tgdeferrable, t.tginitdeferred, p.prosecdef,
                   pg_catalog.pg_get_userbyid(p.proowner) AS owner, p.proconfig[1] AS search_path,
                   pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE') AS public_execute,
                   pg_catalog.has_function_privilege('crm_core_runtime', p.oid, 'EXECUTE') AS runtime_execute
            FROM pg_catalog.pg_trigger t
            JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid
            WHERE n.nspname = 'access' AND NOT t.tgisinternal ORDER BY t.tgname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        self::assertSame([
            'acc_role_permissions_guard_trg', 'acc_roles_invalidate_sessions_trg', 'acc_roles_protect_system_trg',
            'acc_ura_change_trg', 'acc_ura_prevent_last_owner_trg',
        ], array_keys($triggers));
        foreach ($triggers as $name => $trigger) {
            $deferred = $name === 'acc_ura_prevent_last_owner_trg';
            self::assertSame([
                'tgdeferrable' => $deferred, 'tginitdeferred' => $deferred, 'prosecdef' => true,
                'owner' => 'org_tree_reader', 'search_path' => 'search_path=pg_catalog, access, pg_temp',
                'public_execute' => false, 'runtime_execute' => false,
            ], $trigger);
        }
        $helper = $pdo->query(<<<'SQL'
            SELECT provolatile, proparallel, prosecdef, proconfig FROM pg_catalog.pg_proc
            WHERE oid = 'access.scope_rank(varchar)'::regprocedure
            SQL)->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['provolatile' => 'i', 'proparallel' => 's', 'prosecdef' => false, 'proconfig' => null], $helper);
        foreach (DataScope::cases() as $scope) {
            self::assertSame($scope->rank(), self::execute($pdo, 'SELECT access.scope_rank(?)', [$scope->value])->fetchColumn());
        }
        self::assertSame(-1, $pdo->query("SELECT access.scope_rank('unknown')")->fetchColumn());
        self::assertSame(13, (int) $pdo->query(<<<'SQL'
            SELECT count(*) FROM information_schema.columns WHERE table_schema = 'access'
                AND table_name LIKE 'azg#_%' ESCAPE '#'
                AND column_name IN ('tenant_id', 'subject_id', 'actor_id', 'context_id') AND data_type = 'uuid'
            SQL)->fetchColumn());
        self::assertSame(0, (int) $pdo->query(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_constraint c
            JOIN pg_catalog.pg_class source ON source.oid = c.conrelid
            JOIN pg_catalog.pg_class target ON target.oid = c.confrelid
            WHERE c.contype = 'f' AND source.relnamespace = 'access'::regnamespace AND source.relnamespace <> target.relnamespace
            SQL)->fetchColumn());
        foreach ($this->app->make('migrator')->paths() as $path) {
            self::assertStringStartsWith($this->app->databasePath('migrations').DIRECTORY_SEPARATOR, rtrim($path, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
        }
        self::assertFalse($this->app['config']->get('packman.schema.auto_load_migrations'));
        self::assertFalse($this->app['config']->get('packman-schema.auto_load_migrations'));
    }

    public function test_permission_key_and_scope_checks_reject_invalid_sql(): void
    {
        $this->startPostgres();
        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo);
        try {
            $role = $this->insertRole($pdo, self::COMPANY);
            $insert = static fn (string $key, string $scope) => self::execute($pdo, <<<'SQL'
                INSERT INTO access.acc_role_permissions (role_id, module_key, entity_key, action, permission_key, data_scope)
                VALUES (?, 'crm', 'deal', 'view', ?, ?)
                SQL, [$role, $key, $scope]);
            foreach (['ai.*', 'ai.**', 'crm.*'] as $key) {
                self::expectSqlFailure($pdo, static fn () => $insert($key, 'own'), '23514', 'chk_acc_role_perms_key_no_wildcards');
            }
            self::expectSqlFailure($pdo, static fn () => $insert('crm.deal.view', 'company'), '23514', 'permission_scope_exceeds_ceiling');
            $insert('crm.deal.view', 'department');
            self::assertSame(self::COMPANY, $pdo->query('SELECT company_id FROM access.acc_role_permissions')->fetchColumn());
            self::expectSqlFailure($pdo, static fn () => self::execute($pdo,
                "UPDATE access.acc_roles SET scope_ceiling = 'own' WHERE id = ?", [$role]), '23514', 'scope_ceiling_below_existing_permission');
        } finally {
            $pdo->rollBack();
        }
    }

    public function test_direct_pdo_rls_filters_foreign_company_and_requires_account_context(): void
    {
        $this->startPostgres();
        $this->seedRoles();
        $admin = $this->admin->getPdo();
        foreach ([self::COMPANY, $this->companyB] as $company) {
            $customRole = $this->insertRole($admin, $company);
            $principal = UuidV7::generate();
            $assignment = $this->insertAssignment($admin, $company, $principal, $customRole);
            $this->insertSession($admin, $company, $principal, $customRole, $assignment);
            self::execute($admin, <<<'SQL'
                INSERT INTO access.acc_role_permissions (role_id, module_key, entity_key, action, permission_key, data_scope)
                VALUES (?, 'crm', 'deal', 'view', 'crm.deal.view', 'own')
                SQL, [$customRole]);
            self::execute($admin, "INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count) VALUES (?, 'crm.deals.active', 1)",
                [$company]);
        }
        foreach (['crm_core_runtime', 'crm_core_owner'] as $role) {
            $pdo = $role === 'crm_core_runtime' ? $this->pdo($role) : $this->pdo();
            $pdo->beginTransaction();
            try {
                if ($role === 'crm_core_owner') {
                    $pdo->exec('SET LOCAL ROLE crm_core_owner');
                }
                self::assertSame($role, $pdo->query('SELECT current_user')->fetchColumn());
                self::assertSame(0, (int) $pdo->query('SELECT count(*) FROM access.acc_roles')->fetchColumn());
                self::assertSame(0, (int) $pdo->query('SELECT count(*) FROM access.azg_storage_state')->fetchColumn());
            } finally {
                $pdo->rollBack();
            }
            $this->beginScoped($pdo);
            try {
                if ($role === 'crm_core_owner') {
                    $pdo->exec('SET LOCAL ROLE crm_core_owner');
                }
                foreach (['acc_roles', 'acc_role_permissions', 'acc_user_role_assignments',
                    'acc_active_role_sessions', 'acc_quota_counters', 'acc_epoch_fence'] as $table) {
                    $count = static fn (string $company): int => (int) self::execute($pdo,
                        "SELECT count(*) FROM access.{$table} WHERE company_id = ?", [$company])->fetchColumn();
                    self::assertSame(0, $count($this->companyB), "{$role} {$table}");
                    self::assertSame(1, $count(self::COMPANY), "{$role} {$table}");
                }
                self::assertSame(9, (int) $pdo->query('SELECT count(*) FROM access.acc_roles WHERE is_system AND company_id IS NULL')->fetchColumn());
                self::assertSame('uuid', $pdo->query("SELECT schema->>'host_keys' FROM access.azg_storage_state")->fetchColumn());
            } finally {
                $pdo->rollBack();
            }
        }
    }
}
