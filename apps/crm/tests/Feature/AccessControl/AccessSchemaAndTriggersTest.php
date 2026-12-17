<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Access\Domain\DataScope;
use FlexCrm\Modules\Access\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgRoleRepository;
use FlexCrm\Modules\Access\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Tests\CrmCore\Tenancy\RuntimeTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Foundation\Application;
use PDO;
use PDOException;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/Tenancy/SafeTenantRuntimeL1L2Test.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/PostgresRoleProvisioner.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/PostgresSchemaPrivilegeBootstrapper.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/PostgresDefinerBootstrapper.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/Postgres/ClusterRoleBootstrapper.php';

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
        $this->provisioner->create($this->database, 'flexcrm_test_'.$guard->runId().'_tpl_v1');
        $this->created = true;

        $pdo = $this->pdo($adminUser);
        self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
        foreach (ClusterRoleBootstrapper::loginRoleNames() as $role) {
            $this->passwords[$role] = self::liveValue('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        }
        (new ClusterRoleBootstrapper())->bootstrapClusterRoles($pdo, $this->passwords);
        $pdo->exec('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_runtime, crm_core_worker, crm_core_maintenance');
        $marker = $this->pdo('crm_core_runtime')->query(<<<'SQL'
            SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding
             WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'
               AND plane_kind='tenant_data' AND resource_ref='account:' || account_id::text
            SQL)->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['account_id' => self::ACCOUNT, 'resource_ref' => 'account:'.self::ACCOUNT,
            'incarnation' => self::INCARNATION, 'recovery_generation' => self::GENERATION], $marker);
        self::assertSame(self::liveValue('FLEXCRM_DB_ACCOUNT_BINDING_REF'), $marker['resource_ref']);
        self::assertSame(self::liveValue('FLEXCRM_DB_ACCOUNT_INCARNATION'), $marker['incarnation']);
        self::assertSame(self::liveValue('FLEXCRM_DB_ACCOUNT_RECOVERY_GENERATION'), $marker['recovery_generation']);
        $this->accountId = $marker['account_id'];
        unset($marker['account_id']);
        $this->app = $this->bootRuntime(
            static fn (array $route): PDO => new PostgresConnector()->connect($route),
            routeOverrides: $marker + ['host' => $host, 'port' => (int) $port, 'database' => $this->database],
            password: $this->passwords['crm_core_runtime'],
        );
        $this->app['config']->set([
            'database.connections.tenant_direct' => $this->connection,
            'database.connections.tenant_bootstrap_admin' => $this->connection,
        ]);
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
            'tenant_binding' => ['protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres',
                'resource_ref' => 'account:'.$this->accountId, 'incarnation' => self::INCARNATION, 'recovery_generation' => self::GENERATION],
        ]));
        try {
            $db = $this->app['db']->connection('tenant_direct');
            $events = clone $db->getEventDispatcher();
            $events->listen(TransactionBeginning::class, function (TransactionBeginning $event) use ($db): void {
                if ($event->connection === $db) {
                    self::assertSame($this->accountId, $db->scalar(
                        "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$this->accountId], false));
                }
            });
            $db->setEventDispatcher($events);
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
            SQL, [$this->accountId, $company, '{'.$company.'}', $mode]);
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
            INSERT INTO access.acc_roles (account_id, company_id, code, name, scope_ceiling)
            VALUES (?, ?, ?, 'Custom role', ?) RETURNING id
            SQL, [$this->accountId, $company, 'test_'.bin2hex(random_bytes(6)), $scope])->fetchColumn();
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
            INSERT INTO access.acc_active_role_sessions (account_id, session_key, channel, company_id, principal_type, principal_id, active_role_id, assignment_id)
            VALUES (?, ?, 'web_session', ?, 'user', ?, ?, ?) RETURNING id
            SQL, [$this->accountId, bin2hex(random_bytes(32)), $company, $principal, $role, $assignment])->fetchColumn();
    }
}

#[Group('pg-integration')]
final class AccessSchemaAndTriggersTest extends AccessPostgresTestCase
{
    private const array TABLES = [
        'acc_account_epochs', 'acc_app_seat_assignments', 'acc_entity_shares', 'acc_role_assignments',
        'acc_role_preset_lineage', 'acc_seat_mutation_outbox', 'acc_seat_pool_caps', 'acc_subject_epochs',
        'active_role_sessions', 'azg_audit_log', 'azg_panel_state', 'azg_permission_grants', 'azg_permissions',
        'azg_role_grants', 'azg_storage_state', 'azg_subject_revisions', 'entity_field_search_index', 'epoch_fence',
        'node_ancestors', 'quota_counters', 'resource_acls', 'role_permissions', 'roles', 'user_role_assignments',
    ];

    private const array VIEWS = [
        'acc_active_role_sessions', 'acc_epoch_fence', 'acc_node_ancestors', 'acc_quota_counters',
        'acc_resource_acls', 'acc_role_permissions', 'acc_roles', 'acc_user_role_assignments',
    ];

    public function test_host_tables_forced_rls_secdef_triggers_and_zero_vendor_migration_paths(): void
    {
        $this->startPostgres();
        $pdo = $this->admin->getPdo();
        $tables = $pdo->query(<<<'SQL'
            SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity, pg_catalog.pg_get_userbyid(c.relowner) AS owner
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'access' AND c.relkind IN ('r', 'p') ORDER BY c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        self::assertSame(self::TABLES, array_keys($tables));
        foreach ($tables as $table) {
            self::assertSame(['relrowsecurity' => true, 'relforcerowsecurity' => true, 'owner' => 'crm_core_owner'], $table);
        }
        $views = $pdo->query(<<<'SQL'
            SELECT c.relname, c.reloptions, pg_catalog.pg_get_userbyid(c.relowner) AS owner, pg_catalog.pg_get_viewdef(c.oid) AS definition
            FROM pg_catalog.pg_class c WHERE c.relnamespace = 'access'::regnamespace
                AND c.relkind IN ('v', 'm') ORDER BY c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        self::assertSame(self::VIEWS, array_keys($views));
        foreach ($views as $name => $view) {
            self::assertSame('crm_core_owner', $view['owner']);
            self::assertSame('{security_invoker=true}', $view['reloptions']);
            self::assertStringEndsWith('FROM access.'.substr($name, 4).';', trim($view['definition']));
        }
        $this->assertTriggerPrivileges($pdo);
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

    private function assertTriggerPrivileges(PDO $admin): void
    {
        $triggers = $admin->query(<<<'SQL'
            SELECT t.tgname, c.relname, p.oid::regprocedure::text AS signature, t.tgtype, t.tgenabled,
                   t.tgdeferrable, t.tginitdeferred, p.prosecdef, p.prorettype::regtype::text AS result,
                   pg_catalog.pg_get_userbyid(p.proowner) AS owner, p.proconfig,
                   pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE') AS public_execute,
                   pg_catalog.has_function_privilege('crm_core_runtime', p.oid, 'EXECUTE') AS runtime_execute
            FROM pg_catalog.pg_trigger t
            JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
            JOIN pg_catalog.pg_proc p ON p.oid = t.tgfoid
            WHERE c.relnamespace = 'access'::regnamespace AND NOT t.tgisinternal ORDER BY t.tgname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        // pg_trigger.tgtype bit flags: ROW=1, BEFORE=2, INSERT=4, DELETE=8, UPDATE=16.
        $expected = [
            'acc_role_permissions_guard_trg' => ['role_permissions', 'trg_acc_role_permissions_guard', 31],
            'acc_roles_invalidate_sessions_trg' => ['roles', 'trg_acc_roles_invalidate_sessions', 17],
            'acc_roles_protect_system_trg' => ['roles', 'trg_acc_roles_check_company_change', 27],
            'acc_ura_change_trg' => ['user_role_assignments', 'trg_acc_ura_change', 29],
            'acc_ura_prevent_last_owner_trg' => ['user_role_assignments', 'trg_acc_ura_prevent_last_owner', 29],
            'trg_acc_role_assignments_enforce_last_owner' => ['acc_role_assignments', 'enforce_last_account_owner', 27],
            'trg_acc_role_permissions_enforce_last_owner' => ['role_permissions', 'enforce_last_account_owner', 27],
            'trg_active_role_sessions_sync_canonical_columns' => ['active_role_sessions', 'trg_active_role_sessions_sync_canonical_columns', 23],
            'trg_role_permissions_sync_canonical_columns' => ['role_permissions', 'trg_role_permissions_sync_canonical_columns', 23],
            'trg_roles_sync_canonical_columns' => ['roles', 'trg_roles_sync_canonical_columns', 23],
        ];
        self::assertSame(array_keys($expected), array_column($triggers, 'tgname'));
        $runtime = $this->pdo('crm_core_runtime');
        $runtime->beginTransaction();
        try {
            foreach ($triggers as $trigger) {
                $name = $trigger['tgname'];
                [$table, $function, $events] = $expected[$name];
                $deferred = $name === 'acc_ura_prevent_last_owner_trg';
                $invoker = str_ends_with($name, '_sync_canonical_columns');
                self::assertSame([
                    'tgname' => $name, 'relname' => $table, 'signature' => 'access.'.$function.'()',
                    'tgtype' => $events, 'tgenabled' => 'O', 'tgdeferrable' => $deferred, 'tginitdeferred' => $deferred,
                    'prosecdef' => !$invoker, 'result' => 'trigger',
                    'owner' => str_starts_with($name, 'acc_') ? 'org_tree_reader' : 'crm_core_owner',
                    'proconfig' => '{"search_path=pg_catalog, access, pg_temp"}',
                    'public_execute' => $invoker, 'runtime_execute' => $invoker,
                ], $trigger);
                self::expectSqlFailure($runtime, static fn () => $runtime->exec(
                    "ALTER TABLE access.{$table} DISABLE TRIGGER {$name}"), '42501', 'must be owner');
                self::expectSqlFailure($runtime, static fn () => $runtime->exec(
                    "ALTER FUNCTION access.{$function}() RESET ALL"), '42501', 'must be owner');
                if (!$invoker) {
                    self::expectSqlFailure($runtime, static fn () => $runtime->exec(
                        "SELECT access.{$function}()"), '42501', 'permission denied for function');
                }
            }
        } finally {
            $runtime->rollBack();
        }
    }

    public function test_permission_key_and_scope_checks_reject_invalid_sql(): void
    {
        $this->startPostgres();
        $pdo = $this->pdo('crm_core_runtime');
        $this->beginScoped($pdo);
        try {
            $role = $this->insertRole($pdo, self::COMPANY);
            $insert = fn (string $key, string $scope) => self::execute($pdo, <<<'SQL'
                INSERT INTO access.acc_role_permissions (account_id, role_id, module_key, entity_key, action, permission_key, data_scope)
                VALUES (?, ?, 'crm', 'deal', 'view', ?, ?)
                SQL, [$this->accountId, $role, $key, $scope]);
            foreach (['ai.*', 'ai.**', 'crm.*'] as $key) {
                self::expectSqlFailure($pdo, static fn () => $insert($key, 'own'), '23514', 'chk_acc_role_perms_key_no_wildcards');
            }
            self::expectSqlFailure($pdo, static fn () => $insert('crm.deal.view', 'company'), '23514', 'permission_scope_exceeds_ceiling');
            self::assertSame(1, $insert('crm.deal.view', 'department')->rowCount());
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
        $admin = $this->admin->getPdo();
        foreach ([self::COMPANY, $this->companyB] as $company) {
            $customRole = $this->insertRole($admin, $company);
            $principal = $company === self::COMPANY ? self::ACTOR : UuidV7::generate();
            $assignment = $this->insertAssignment($admin, $company, $principal, $customRole);
            $session = $this->insertSession($admin, $company, $principal, $customRole, $assignment);
            $keys[$company] = $this->admin->table('access.acc_active_role_sessions')->where('id', $session)->value('session_key');
            $roles[$company] = $customRole;
            $principals[$company] = $principal;
            $sessions[$company] = $session;
            self::execute($admin, <<<'SQL'
                INSERT INTO access.acc_role_permissions (account_id, role_id, module_key, entity_key, action, permission_key, data_scope)
                VALUES (?, ?, 'crm', 'deal', 'view', 'crm.deal.view', 'own')
                SQL, [$this->accountId, $customRole]);
            self::execute($admin, "INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count) VALUES (?, 'crm.deals.active', 1)",
                [$company]);
        }
        $foreignAccount = UuidV7::generate();
        $accountTables = ['acc_roles' => $roles, 'acc_role_permissions' => $roles, 'acc_active_role_sessions' => $sessions];
        foreach (['crm_core_runtime', 'crm_core_worker', 'crm_core_owner'] as $role) {
            $owner = $role === 'crm_core_owner';
            $pdo = $owner ? $this->pdo() : $this->pdo($role);
            foreach ([null, $foreignAccount, self::ACCOUNT] as $account) {
                $pdo->beginTransaction();
                try {
                    if ($owner) {
                        $pdo->exec('SET LOCAL ROLE crm_core_owner');
                    }
                    self::assertSame($role, $pdo->query('SELECT current_user')->fetchColumn());
                    self::execute($pdo, <<<'SQL'
                        SELECT pg_catalog.set_config('flexcrm.company_id', ?, true),
                               pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                               pg_catalog.set_config('flexcrm.company_mode', 'scoped', true),
                               pg_catalog.set_config('flexcrm.actor_id', ?, true)
                        SQL, [self::COMPANY, '{'.self::COMPANY.'}', self::ACTOR]);
                    if ($account !== null) {
                        self::execute($pdo, "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$account]);
                    }
                    $ownAccount = $account === self::ACCOUNT;
                    foreach ($accountTables as $table => $references) {
                        $column = $table === 'acc_role_permissions' ? 'role_id' : 'id';
                        $visible = $pdo->query("SELECT company_id, {$column} FROM access.{$table}")->fetchAll(PDO::FETCH_ASSOC);
                        if (!$ownAccount) {
                            self::assertSame([], $visible, "{$role} {$table}");
                            continue;
                        }
                        $companyRows = array_filter($visible, static fn (array $row): bool => $row['company_id'] !== null);
                        $expected = $owner ? ($table === 'acc_active_role_sessions' ? [self::COMPANY => $sessions[self::COMPANY]] : []) : $references;
                        self::assertCount(count($expected), $companyRows);
                        $actual = array_column($companyRows, $column, 'company_id');
                        ksort($expected);
                        ksort($actual);
                        self::assertSame($expected, $actual);
                    }
                    if (!$ownAccount) {
                        if ($account === null) {
                            self::assertSame(0, $pdo->query('SELECT count(*) FROM access.azg_storage_state')->fetchColumn());
                        }
                        continue;
                    }
                    foreach (['acc_user_role_assignments', 'acc_quota_counters', 'acc_epoch_fence'] as $table) {
                        $count = static fn (string $company): int => (int) self::execute($pdo,
                            "SELECT count(*) FROM access.{$table} WHERE company_id = ?", [$company])->fetchColumn();
                        self::assertSame(0, $count($this->companyB), "{$role} {$table}");
                        self::assertSame(1, $count(self::COMPANY), "{$role} {$table}");
                    }
                    self::assertSame('uuid', $pdo->query("SELECT schema->>'host_keys' FROM access.azg_storage_state")->fetchColumn());
                    if (!$owner) {
                        $db = new PostgresConnection($pdo);
                        $roleRepository = new PgRoleRepository();
                        $listed = array_column($roleRepository->listRoles($db, self::COMPANY), 'id');
                        self::assertContains($roles[self::COMPANY], $listed);
                        self::assertNotContains($roles[$this->companyB], $listed);
                        self::assertSame($roles[self::COMPANY], $roleRepository->findRole($db, self::COMPANY, $roles[self::COMPANY], false)->id);
                        self::expectAccessProblem('access.resource_not_found', 404, fn () =>
                            $roleRepository->findRole($db, self::COMPANY, $roles[$this->companyB], false));
                        $repository = $this->app->make(PgActiveRoleSessionRepository::class);
                        $find = static fn (string $key, string $actor) => $repository->findWebSession($db, $key, $actor, self::COMPANY, false);
                        self::assertSame($sessions[self::COMPANY], $find($keys[self::COMPANY], self::ACTOR)->id);
                        self::expectAccessProblem('access.tenant_scope_mismatch', 403, fn () =>
                            $find($keys[$this->companyB], self::ACTOR));
                        self::expectAccessProblem('access.active_role_mismatch', 409, fn () =>
                            $find($keys[$this->companyB], $principals[$this->companyB]));
                    }
                } finally {
                    $pdo->rollBack();
                }
            }
        }
    }

    public function test_system_presets_are_seeded_for_the_bound_account(): void
    {
        $this->startPostgres();
        $this->seedRoles();
        $expected = ['system_account_owner', 'system_company_admin', 'system_department_head',
            'system_employee', 'system_external_collaborator'];
        $lineage = $this->admin->table('access.acc_role_preset_lineage')->orderBy('preset_key')->get();
        self::assertCount(5, $lineage);
        self::assertSame([$this->accountId], $lineage->pluck('account_id')->unique()->all());
        $grants = [];
        $catalog = SystemRoleCatalogSeeder::defaultCatalog();
        foreach ($catalog->presets as $preset) {
            if (!in_array($preset['role_code'], $expected, true)) {
                continue;
            }
            foreach ($preset['permission_keys'] as $key) {
                if ($catalog->get($key)?->tariffSlot === 'plan:base') {
                    $grants[] = ['slug' => $preset['role_code'], 'permission_key' => $key, 'account_id' => $this->accountId];
                }
            }
        }
        self::assertNotEmpty($grants);
        usort($grants, static fn (array $a, array $b) => [$a['slug'], $a['permission_key']] <=> [$b['slug'], $b['permission_key']]);
        $observed = [];
        foreach (['crm_core_runtime', 'crm_core_worker', 'crm_core_owner'] as $role) {
            $owner = $role === 'crm_core_owner';
            $pdo = $owner ? $this->pdo() : $this->pdo($role);
            foreach ([null, UuidV7::generate(), $this->accountId] as $account) {
                $pdo->beginTransaction();
                try {
                    if ($owner) {
                        $pdo->exec('SET LOCAL ROLE crm_core_owner');
                    }
                    self::assertSame($role, $pdo->query('SELECT current_user')->fetchColumn());
                    if ($account !== null) {
                        self::execute($pdo, "SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)", [$account]);
                    }
                    $rows = $pdo->query('SELECT slug, is_system, company_id, account_id FROM access.acc_roles ORDER BY slug')
                        ->fetchAll(PDO::FETCH_ASSOC);
                    $permissions = $pdo->query(<<<'SQL'
                        SELECT r.slug, p.permission_key, p.account_id
                          FROM access.acc_role_permissions p LEFT JOIN access.acc_roles r ON r.id = p.role_id
                         ORDER BY r.slug COLLATE "C", p.permission_key COLLATE "C"
                        SQL)->fetchAll(PDO::FETCH_ASSOC);
                    if ($owner || $account !== $this->accountId) {
                        self::assertSame([], $rows);
                        self::assertSame([], $permissions);
                    } else {
                        $observed[$role] = [$rows, $permissions];
                    }
                } finally {
                    $pdo->rollBack();
                }
            }
        }
        $presets = array_map(fn (string $slug): array => ['slug' => $slug, 'is_system' => true,
            'company_id' => null, 'account_id' => $this->accountId], $expected);
        self::assertSame(['crm_core_runtime' => [$presets, $grants], 'crm_core_worker' => [$presets, $grants]], $observed);
    }

    private static function expectAccessProblem(string $code, int $status, callable $lookup): void
    {
        try {
            $lookup();
            self::fail('A foreign role or session was accepted');
        } catch (DomainProblem $problem) {
            self::assertSame($code, $problem->errorCode);
            self::assertSame($status, $problem->httpStatus());
        }
    }
}
