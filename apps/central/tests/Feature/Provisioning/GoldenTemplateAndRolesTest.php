<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use DateTimeImmutable;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\DbVerify\RoleMatrixVerifier;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\GoldenTemplateBuilder;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTenantCatalogInitializer;
use FlexCrm\Modules\Provisioning\Infrastructure\Provisioning\GrantsApplier as ProvisioningGrants;
use FlexCrm\Modules\Provisioning\Infrastructure\Templates\SchemaDigestCalculator as SignedSchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Infrastructure\Verification\CatalogVerifier as CentralCatalogVerifier;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Proxyma\Database\HostMigrationTransaction;
use RuntimeException;
use Tenant\Postgres\Data\Provisioning\TemplateTrust;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\TemplateIntegrityLock;
use Tenant\Postgres\Internal\Database\TemplateIntegrityVerifier;

require_once dirname(__DIR__, 5).'/packages/runtime/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $roots = [
        'FlexCrm\\Modules\\Provisioning\\' => dirname(__DIR__, 5).'/modules/central/Provisioning/src/',
        'FlexCrm\\DbVerify\\' => dirname(__DIR__, 5).'/tools/db-verify/src/',
    ];
    foreach ($roots as $prefix => $baseDir) {
        if (str_starts_with($class, $prefix)) {
            $path = $baseDir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
});

final class GoldenTemplateAndRolesTest extends TestCase
{
    private const int TEMPLATE_VERSION = 2;

    #[Group('unit')]
    public function test_cluster_role_definitions_match_manifest_role_policy_and_timeouts(): void
    {
        $roles = ClusterRoleBootstrapper::roleDefinitions();
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/cells.json'), true, flags: JSON_THROW_ON_ERROR);
        $prefixes = array_column($manifest['cells'], 'db_role_prefix');
        self::assertCount(6, array_unique($prefixes));
        self::assertEqualsCanonicalizing($prefixes, ClusterRoleBootstrapper::CELL_PREFIXES);
        $cellRoles = [];
        $logins = ['flexcrm_archiver', 'flexcrm_replicator'];
        foreach ($prefixes as $prefix) {
            foreach ($manifest['role_suffixes'] as $suffix) {
                $name = $prefix.$suffix;
                $cellRoles[] = $name;
                if ($suffix !== '_owner') {
                    $logins[] = $name;
                }
                self::assertArrayHasKey($name, $roles);
                self::assertSame($suffix !== '_owner', $roles[$name]['login']);
                self::assertSame($suffix === '_migrator' ? $prefix.'_owner' : null, $roles[$name]['member_of']);
                self::assertSame(in_array($suffix, ['_migrator', '_maintenance'], true), $roles[$name]['inherit']);
                self::assertFalse($roles[$name]['bypassrls']);
                self::assertFalse($roles[$name]['replication']);
            }
        }
        foreach ($manifest['utility_roles'] as $name) {
            self::assertArrayHasKey($name, $roles);
            self::assertSame($name !== 'org_tree_reader', $roles[$name]['login']);
            self::assertSame($name === 'flexcrm_replicator', $roles[$name]['replication']);
            self::assertTrue($roles[$name]['bypassrls']);
            self::assertFalse($roles[$name]['inherit']);
            self::assertNull($roles[$name]['member_of']);
        }
        $declaration = (new GrantsApplier())->declaration();
        $expected = [...$cellRoles, ...$manifest['utility_roles']];
        self::assertCount(33, $expected);
        self::assertCount(26, $logins);
        self::assertSame([], preg_grep('/^comms_social_/', array_keys($roles)));
        self::assertRoleSet($expected, array_keys($roles));
        self::assertRoleSet($expected, [...$declaration['trusted_cell_roles'], ...$declaration['utility_roles']]);
        self::assertRoleSet($cellRoles, $declaration['trusted_cell_roles']);
        self::assertRoleSet($logins, ClusterRoleBootstrapper::loginRoleNames());

        $bypassRls = array_keys(array_filter($roles, static fn (array $r): bool => $r['bypassrls']));
        sort($bypassRls);
        self::assertSame(['flexcrm_archiver', 'flexcrm_replicator', 'org_tree_reader'], $bypassRls);
        self::assertFalse($roles['org_tree_reader']['login']);
        self::assertTrue($roles['flexcrm_archiver']['login']);
        self::assertTrue($roles['flexcrm_replicator']['login']);
        self::assertTrue($roles['flexcrm_replicator']['replication']);

        foreach (ClusterRoleBootstrapper::CELL_PREFIXES as $prefix) {
            self::assertFalse($roles[$prefix.'_owner']['login']);
            self::assertSame($prefix.'_owner', $roles[$prefix.'_migrator']['member_of']);
            foreach (['_runtime', '_worker'] as $suffix) {
                $r = $roles[$prefix.$suffix];
                self::assertTrue($r['login']);
                self::assertFalse($r['inherit']);
                self::assertFalse($r['bypassrls']);
                self::assertFalse($r['replication']);
            }
            self::assertSame([
                'statement_timeout' => '5s',
                'lock_timeout' => '1s',
                'idle_in_transaction_session_timeout' => '10s',
                'transaction_timeout' => '30s',
            ], $roles[$prefix.'_runtime']['timeouts']);
            self::assertSame([
                'statement_timeout' => '30s',
                'lock_timeout' => '2s',
                'idle_in_transaction_session_timeout' => '15s',
                'transaction_timeout' => '60s',
            ], $roles[$prefix.'_worker']['timeouts']);
        }
    }

    /** @param list<string> $expected @param list<string> $actual */
    private static function assertRoleSet(array $expected, array $actual): void
    {
        self::assertSame($expected, array_values(array_unique($expected)));
        self::assertSame($actual, array_values(array_unique($actual)));
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        self::assertSame($expected, $actual);
    }

    #[Group('unit')]
    public function test_grants_applier_and_verifiers_share_single_canonical_acl_declaration(): void
    {
        $applier = new GrantsApplier();
        $declaration = $applier->declaration();

        self::assertCount(30, $declaration['trusted_cell_roles']);
        self::assertSame(['org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator'], $declaration['utility_roles']);
        self::assertSame(['cp_migrator', 'cp_maintenance'], $declaration['database_connect_roles']['template']);
        self::assertCount(8, CatalogVerifier::GATE_ASSERTION_IDS);
        self::assertSame('v1_cluster_roles', CatalogVerifier::GATE_ASSERTION_IDS['V1']);
        self::assertSame('v8_views_hygiene_digest', CatalogVerifier::GATE_ASSERTION_IDS['V8']);

        $restrictedTables = array_column($declaration['restricted_tables'], 'table');
        self::assertContains('org.org_users', $restrictedTables);
        self::assertContains('tasks.sys_wakeups', $restrictedTables);
        self::assertContains('files.doc_legal_holds', $restrictedTables);
        self::assertContains('messenger.msg_realtime_publish_intents', $restrictedTables);

        $digest = new SchemaDigestCalculator();
        $left = $digest->encodeSortedJson(['b' => ['y' => 2, 'x' => 1], 'a' => 'ok']);
        $right = $digest->encodeSortedJson(['a' => 'ok', 'b' => ['x' => 1, 'y' => 2]]);
        self::assertSame($left, $right);
    }

    #[Group('unit')]
    public function test_golden_template_builder_enforces_s21_and_validates_inputs_fail_closed(): void
    {
        $builder = new GoldenTemplateBuilder();
        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->method('inTransaction')->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('S21 violation');
        $builder->build(
            $mockPdo,
            $mockPdo,
            static fn (): PDO => $mockPdo,
            1,
            [['cell' => 'crm', 'paths' => ['vendor/axiomasoft/tenant-postgres/database/migrations/2026_01_01_000001.php']]],
        );
    }

    #[Group('unit')]
    public function test_golden_template_builder_rejects_auto_load_migrations_enabled_and_bad_version(): void
    {
        $builder = new GoldenTemplateBuilder();
        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->method('inTransaction')->willReturn(false);

        try {
            $builder->build($mockPdo, $mockPdo, static fn (): PDO => $mockPdo, 0);
            self::fail('Version 0 must be rejected.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('auto_load_migrations');
        $builder->build($mockPdo, $mockPdo, static fn (): PDO => $mockPdo, 1, [], ['auto_load_migrations' => true]);
    }

    #[Group('pg-integration')]
    public function test_default_acl_snapshot_preserves_catalog_rows_and_digest_on_pg19(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $admin = self::env('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $catalog = (new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'), $admin, $password))->catalog();
        $database = 'flexcrm_test_'.$guard->runId().'_cp';
        $provisioner = new GuardedPostgresProvisioner($guard, $catalog, new TestRunJournal($guard));
        $provisioner->create($database);
        try {
            $db = (new PostgresAdmin($host, $port, $database, $admin, $password))->catalog()->pdo();
            self::assertSame(19, intdiv((int) $db->query('SHOW server_version_num')->fetchColumn(), 10000));
            $db->exec(<<<'SQL'
                CREATE SCHEMA provisioning AUTHORIZATION cp_owner;
                ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA provisioning
                    GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
                ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA provisioning
                    GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
                SQL);
            $expected = $db->query(<<<'SQL'
                SELECT 'default' AS kind,
                       pg_catalog.format('%s:%s:%s', r.rolname, n.nspname, d.defaclobjtype) AS id,
                       d.defaclacl::text AS acl
                  FROM pg_catalog.pg_default_acl d
                  JOIN pg_catalog.pg_roles r ON r.oid = d.defaclrole
                  JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace
                 ORDER BY d.defaclobjtype::text COLLATE "C"
                SQL)->fetchAll(PDO::FETCH_ASSOC);
            self::assertCount(2, $expected);
            $applier = new GrantsApplier();
            $first = $applier->snapshotAclState($db);
            self::assertSame($expected, array_values(array_filter($first, static fn (array $row): bool => $row['kind'] === 'default')));
            $digest = static fn (array $state): string => hash('sha256', json_encode(
                $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
            self::assertSame($digest($first), $digest($applier->snapshotAclState($db)));
        } finally {
            unset($db);
            $provisioner->drop($database, $database);
        }
    }

    #[Group('pg-integration')]
    public function test_builds_golden_template_with_manifest_roles_live_verifier_wal_log_clone_and_negatives(): void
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
        $crmTemplate = "flexcrm_test_{$runId}_tpl_v1";
        $before = $catalog->ownership($crmTemplate);
        self::assertNotNull($before);
        $templateDb = "flexcrm_test_{$runId}_tpl_v".self::TEMPLATE_VERSION;
        $cloneDb = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$runId;
        $pid = getmypid() ?: 1;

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
        $createdExtra = [];
        try {
            $controlDba = $connect($controlDb, null);
            $bootstrapper = new ClusterRoleBootstrapper();
            $passwords = [];
            foreach (ClusterRoleBootstrapper::loginRoleNames() as $loginRole) {
                $passwords[$loginRole] = self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($loginRole));
            }
            $roleReport = $bootstrapper->bootstrapClusterRoles($controlDba, $passwords);
            self::assertSame(33, $roleReport['roles_provisioned']);

            // Prepare Control Plane catalog tables (`tenant_pg_templates`, `cp_provisioning_sagas`, etc.).
            $controlDba->exec('ALTER DATABASE "'.$controlDb.'" OWNER TO cp_owner');
            $controlDba->exec('CREATE SCHEMA IF NOT EXISTS integration AUTHORIZATION cp_owner');
            $controlDba->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');
            $controlDba->exec('CREATE SCHEMA provisioning AUTHORIZATION cp_owner');
            $controlDba->exec('GRANT USAGE, CREATE ON SCHEMA provisioning TO cp_migrator');
            $this->runControlPlaneMigrations($controlDb, $host, $port, $passwords['cp_migrator']);

            $kp = sodium_crypto_sign_keypair();
            $publicKeyB64Url = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($kp)), '+/', '-_'), '=');
            $secretKeyB64Url = rtrim(strtr(base64_encode(sodium_crypto_sign_secretkey($kp)), '+/', '-_'), '=');

            $verifier = new CatalogVerifier();
            $applier = new GrantsApplier();
            $builder = new GoldenTemplateBuilder($bootstrapper);

            $build = $builder->build(
                $controlDba,
                $controlDba,
                $connect,
                self::TEMPLATE_VERSION,
                [
                    [
                        'cell' => 'crm',
                        'sql' => [
                            <<<'SQL'
                            SET LOCAL ROLE crm_core_owner;
                            CREATE TABLE org.org_tree_meta (
                                id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
                                hierarchy_epoch bigint NOT NULL DEFAULT 1,
                                updated_at timestamptz NOT NULL DEFAULT now()
                            );
                            INSERT INTO org.org_tree_meta (id, hierarchy_epoch) VALUES (1, 1);
                            REVOKE ALL ON TABLE org.org_tree_meta FROM PUBLIC;
                            REVOKE INSERT, UPDATE, DELETE ON TABLE org.org_tree_meta FROM crm_core_runtime, crm_core_worker;
                            GRANT SELECT ON TABLE org.org_tree_meta TO crm_core_runtime, crm_core_worker;

                            CREATE TABLE org.org_departments (
                                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                                company_id uuid NOT NULL,
                                name text NOT NULL
                            );
                            CREATE INDEX idx_org_departments_company ON org.org_departments (company_id, id);
                            ALTER TABLE org.org_departments ENABLE ROW LEVEL SECURITY;
                            ALTER TABLE org.org_departments FORCE ROW LEVEL SECURITY;
                            CREATE POLICY p_org_departments_select ON org.org_departments
                                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                                USING (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]));
                            CREATE POLICY p_org_departments_insert ON org.org_departments
                                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                                WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                            CREATE POLICY p_org_departments_update ON org.org_departments
                                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
                                WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                            CREATE POLICY p_org_departments_delete ON org.org_departments
                                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                                USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid));
                            CREATE POLICY p_org_departments_system ON org.org_departments
                                AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
                                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');

                            CREATE OR REPLACE FUNCTION org.resolve_visible_companies(p_actor_id uuid, p_root_company_id uuid, p_mode text)
                            RETURNS uuid[]
                            LANGUAGE sql STABLE SECURITY DEFINER
                            SET search_path = pg_catalog, org, ext, pg_temp
                            AS $fn$
                                SELECT CASE
                                    WHEN p_actor_id IS NULL OR NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '') IS NULL
                                      OR p_actor_id IS DISTINCT FROM NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid
                                    THEN ARRAY[]::uuid[]
                                    ELSE ARRAY[p_root_company_id]
                                END;
                            $fn$;
                            RESET ROLE;
                            SQL,
                        ],
                    ],
                ],
                [
                    'template_db_name' => $templateDb,
                    'ownership_comment' => $guard->ownershipTag($runId, 'template', $pid),
                    'definer_owners' => ['org.resolve_visible_companies' => 'org_tree_reader'],
                    'definer_execute_grants' => ['org.resolve_visible_companies' => ['crm_core_runtime', 'crm_core_worker']],
                    'signing_key' => ['key_id' => 'k1', 'secret_key_base64url' => $secretKeyB64Url],
                    'catalog_verifier' => static fn (PDO $pdo, string $target, bool $staging): array => $verifier->verify($pdo, $target, $staging),
                ],
            );
            $createdExtra[] = $templateDb;

            self::assertSame(self::TEMPLATE_VERSION, $build['version']);
            self::assertSame('template:v'.self::TEMPLATE_VERSION, $build['marker']['resource_ref']);
            self::assertSame(self::TEMPLATE_VERSION, $build['manifest']['payload']['template_version']);
            self::assertSame($templateDb, $build['manifest']['payload']['db_name']);
            self::assertTrue($build['verification']['passed']);
            self::assertSame(['tenant_binding'], $build['verification']['public_tables']);
            self::assertSame(1, $build['verification']['template_marker_rows']);
            self::assertTrue($build['verification']['template_allow_connections']);

            $tplPdo = $connect($templateDb, null);
            // Re-running bootstrapDefinerFunctions without overrides preserves org_tree_reader ownership and caller grants.
            $bootstrapper->bootstrapDefinerFunctions($tplPdo);
            $fnOwner = $tplPdo->query(<<<'SQL'
                SELECT pg_catalog.pg_get_userbyid(p.proowner) AS owner,
                       pg_catalog.has_function_privilege('crm_core_runtime', p.oid, 'EXECUTE') AS rt_exec,
                       pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE') AS pub_exec
                  FROM pg_catalog.pg_proc p
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                 WHERE n.nspname = 'org' AND p.proname = 'resolve_visible_companies'
                SQL)->fetch(PDO::FETCH_ASSOC);
            self::assertSame('org_tree_reader', $fnOwner['owner']);
            self::assertTrue((bool) $fnOwner['rt_exec']);
            self::assertFalse((bool) $fnOwner['pub_exec']);

            // Re-running bootstrapClusterRoles reconciles unexpected role memberships.
            $controlDba->exec('GRANT cp_owner TO cp_runtime');
            $bootstrapper->bootstrapClusterRoles($controlDba, $passwords);
            $unexpectedMember = $controlDba->query(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_auth_members m
                  JOIN pg_catalog.pg_roles child ON child.oid = m.member
                 WHERE child.rolname = 'cp_runtime'
                SQL)->fetchColumn();
            self::assertSame(0, (int) $unexpectedMember);

            $g1 = $applier->apply($tplPdo, 'template');
            $g2 = $applier->apply($tplPdo, 'template');
            self::assertSame($g1['acl_sha256'], $g2['acl_sha256']);

            $matrixVerifier = new RoleMatrixVerifier($applier);
            $tplMatrix = $matrixVerifier->verify($tplPdo, 'template');
            self::assertTrue($tplMatrix['passed']);
            unset($tplPdo);

            // Verify live TemplateIntegrityVerifier succeeds against template_flexcrm_vN (FM-25).
            $this->assertLiveTemplateIntegrityVerifierSucceeds(
                $controlDb, $host, $port, $passwords['cp_migrator'],
                $build['template_id'], $build['manifest'], ['k1' => $publicKeyB64Url],
            );

            // Clone test account DB via STRATEGY WAL_LOG, harden post-clone ACLs (FM-10), stamp pg:<uuid>, and verify V1..V8 + digest.
            $controlDba->exec("CREATE DATABASE \"{$cloneDb}\" TEMPLATE \"{$templateDb}\" STRATEGY WAL_LOG");
            $controlDba->exec("COMMENT ON DATABASE \"{$cloneDb}\" IS ".$controlDba->quote($guard->ownershipTag($runId, 'account', $pid)));
            $createdExtra[] = $cloneDb;

            $clonePdo = $connect($cloneDb, null);
            $applier->apply($clonePdo, 'account');
            // Verify cp_migrator can update public.tenant_binding in-place under RLS (MarkerWriter parity).
            $clonePdo->exec('GRANT CONNECT ON DATABASE "'.$cloneDb.'" TO cp_migrator');
            $migratorClonePdo = $connect($cloneDb, 'cp_migrator');
            $accountRef = 'pg:018f0000-0000-7000-8000-000000000001';
            $updateStmt = $migratorClonePdo->prepare("UPDATE public.tenant_binding SET protocol = 'tenant.binding/1', resource_ref = ? WHERE singleton = true");
            self::assertTrue($updateStmt->execute([$accountRef]));
            self::assertSame(1, $updateStmt->rowCount());
            unset($migratorClonePdo);
            $applier->apply($clonePdo, 'account');

            $cloneReport = $verifier->verify($clonePdo, 'account');
            self::assertTrue($cloneReport['passed'], json_encode($cloneReport, JSON_THROW_ON_ERROR));
            self::assertSame($build['schema_digest'], $cloneReport['schema_digest']);

            $accountMatrix = $matrixVerifier->verify($clonePdo, 'account', static fn (string $role): PDO => $connect($cloneDb, $role));
            self::assertTrue($accountMatrix['passed'], json_encode($accountMatrix, JSON_THROW_ON_ERROR));

            // Negative V1/V3/V6/V7/V8 checks on isolated clone DB:
            $clonePdo->exec('CREATE TABLE public.leak_probe (id int)');
            $negPublic = $verifier->verify($clonePdo, 'account');
            self::assertFalse($negPublic['passed']);
            self::assertGreaterThan(0, $negPublic['violations']);
            $clonePdo->exec('DROP TABLE public.leak_probe');

            $clonePdo->exec('CREATE VIEW org.v_plain_departments AS SELECT id, company_id FROM org.org_departments');
            $negView = $verifier->verify($clonePdo, 'account');
            self::assertFalse($negView['passed']);
            $v6 = array_values(array_filter($negView['assertions'], static fn (array $a): bool => $a['gate'] === 'V6'))[0];
            self::assertFalse($v6['passed']);
            $clonePdo->exec('DROP VIEW org.v_plain_departments');

            $clonePdo->exec(<<<'SQL'
                CREATE FUNCTION org.unsafe_secdef_fn() RETURNS integer
                LANGUAGE sql SECURITY DEFINER
                SET search_path = pg_catalog, public
                AS $$ SELECT 1 $$;
                SQL);
            $negDefiner = $verifier->verify($clonePdo, 'account');
            self::assertFalse($negDefiner['passed']);
            $v7 = array_values(array_filter($negDefiner['assertions'], static fn (array $a): bool => $a['gate'] === 'V7'))[0];
            self::assertFalse($v7['passed']);

            // Retire guard refuses < 24h retention.
            self::assertFalse($builder->retireTemplate($controlDba, $controlDba, self::TEMPLATE_VERSION, new DateTimeImmutable('-1 hour')));
        } finally {
            foreach (array_reverse($createdExtra) as $db) {
                $provisioner->drop($db, $db);
            }
            $provisioner->drop($controlDb, $controlDb);
            self::assertSame($before, $catalog->ownership($crmTemplate));
        }
    }

    private function runControlPlaneMigrations(string $database, string $host, string $port, string $password): void
    {
        $cell = dirname(__DIR__, 3);
        $app = require $cell.'/bootstrap/app.php';
        try {
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
        $config = $app->make('config');
        foreach (['pgsql', 'control_plane', 'tenant_pg_catalog'] as $name) {
            $config->set("database.connections.{$name}", array_replace($config->get("database.connections.{$name}"), [
                'url' => null, 'host' => $host, 'port' => $port, 'database' => $database,
                'username' => 'cp_migrator', 'password' => $password,
            ]));
        }
        /** @var Migrator $migrator */
        $migrator = $app->make('migrator');
        $migrator->setConnection('control_plane');
        $migrator->getRepository()->createRepository();
        $migrator->run([$app->databasePath('migrations')]);
        $app->make('db')->disconnect('control_plane');
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, string>  $trustedKeys
     */
    private function assertLiveTemplateIntegrityVerifierSucceeds(
        string $controlDb,
        string $host,
        string $port,
        string $cpMigratorPassword,
        string $templateId,
        array $manifest,
        array $trustedKeys,
    ): void {
        $cell = dirname(__DIR__, 3);
        /** @var Application $app */
        $app = require $cell.'/bootstrap/app.php';
        try {
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }
        $config = $app->make('config');
        $config->set('database.connections.tenant_pg_catalog', array_replace($config->get('database.connections.tenant_pg_catalog'), [
            'url' => null, 'host' => $host, 'port' => $port, 'database' => $controlDb,
            'username' => 'cp_migrator', 'password' => $cpMigratorPassword,
        ]));
        /** @var DatabaseManager $dbManager */
        $dbManager = $app->make('db');
        $integrity = new TemplateIntegrityVerifier(
            'tenant_pg_catalog',
            new SchemaCatalogueSerializer(),
            new TemplateIntegrityLock(),
            new TemplateTrust([$templateId => $manifest], $trustedKeys),
            $dbManager,
            new ConnectionFactory(new Container()),
        );
        $integrity->verifyCurrent(self::TEMPLATE_VERSION);
        $dbManager->disconnect('tenant_pg_catalog');
    }

    #[Group('pg-integration')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_proxyma_seq44_uses_the_central_migrator_transaction(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('TEST_PGHOST');
        $database = 'flexcrm_test_'.$guard->runId().'_tpl_v44';
        $port = self::env('TEST_PGPORT');
        $admin = new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'),
            self::env('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
        $provisioner = new GuardedPostgresProvisioner($guard, $admin->catalog(), new TestRunJournal($guard));
        $provisioner->create($database);
        $root = dirname(__DIR__, 5);
        try {
            $admin->catalog()->pdo()->exec('GRANT CREATE ON DATABASE "'.$database.'" TO ai_gateway_owner');
            $app = require $root.'/apps/central/bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $manager = $app->make(DatabaseManager::class);
            self::assertTrue($app->bound(HostMigrationTransaction::class));
            self::assertNull($app->getProvider(\Proxyma\Laravel\ProxymaServiceProvider::class));
            config(['database.connections.tenant_direct' => [
                'driver' => 'pgsql', 'database' => $database, 'host' => $host, 'port' => $port,
                'username' => 'ai_gateway_migrator', 'password' => self::env('FLEXCRM_DB_PASSWORD_AI_GATEWAY_MIGRATOR'),
            ]]);
            $manager->usingConnection('tenant_direct', function () use ($manager, $root): void {
                $db = $manager->connection();
                $manifest = json_decode(file_get_contents($root.'/architecture/manifests/tenant-migrations.json'),
                    true, flags: JSON_THROW_ON_ERROR);
                $matches = array_values(array_filter($manifest['migrations'], static fn (array $row): bool => $row['seq'] === 44));
                self::assertCount(1, $matches);
                $entry = $matches[0];
                self::assertSame('ai', $entry['cell']);
                self::assertSame('ai:2026_07_01_000002_create_tenant_ai_pxm_base_egress_tables', $entry['migration_id']);
                self::assertSame(['ai_pxm'], $entry['target_schemas']);
                self::assertTrue($entry['transactional']);
                $path = $root.'/'.$entry['path'];
                self::assertSame($entry['checksum_sha256'], hash_file('sha256', $path));
                $migration = require $path;
                $pdo = $db->getPdo();
                $db->beginTransaction();
                try {
                    self::assertSame($pdo, $db->getPdo());
                    self::assertTrue($pdo->inTransaction());
                    foreach (['foreign_connection' => 'ai_pxm', 'tenant_direct' => 'foreign_schema'] as $name => $schema) {
                        try {
                            (new HostMigrationTransaction($name, $schema))->connection($manager);
                            self::fail('A foreign host connection or schema was accepted.');
                        } catch (\LogicException $ex) {
                            self::assertStringContainsString('Proxyma requires', $ex->getMessage());
                        }
                    }
                    $migration->up();
                    self::assertSame($pdo, $db->getPdo());
                    self::assertTrue($pdo->inTransaction());
                    $expected = array_map(static fn (string $noun): string => 'pxm_'.$noun, [
                        'encrypted_secrets', 'endpoints', 'routes', 'route_profiles', 'route_profile_members',
                        'targets', 'policy_heads', 'policy_revisions', 'bindings', 'binding_revisions', 'operations',
                        'demands', 'demand_scopes', 'permits', 'attempts', 'budgets', 'quota_windows', 'quota_reservations',
                        'reconcile_cursors', 'temporary_artifacts', 'reservations', 'route_health', 'profile_health',
                        'route_target_health', 'target_health', 'observations', 'observation_applications', 'audit_events',
                        'shared_route_grants', 'catalog_command_receipts', 'probe_claims',
                    ]);
                    $expected[] = 'webhook_delivery_receipts';
                    sort($expected, SORT_STRING);
                    $tables = $pdo->query(<<<'SQL'
                        SELECT relname, pg_catalog.pg_get_userbyid(relowner) AS owner, relrowsecurity, relforcerowsecurity
                          FROM pg_catalog.pg_class WHERE relnamespace = 'ai_pxm'::regnamespace
                           AND relkind IN ('r', 'p') ORDER BY relname COLLATE "C"
                        SQL)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
                    self::assertSame($expected, array_keys($tables));
                    foreach ($tables as $table => $attributes) {
                        self::assertSame(['owner' => 'ai_gateway_owner', 'relrowsecurity' => true,
                            'relforcerowsecurity' => true], $attributes, $table);
                    }
                } finally {
                    $db->rollBack();
                }
                self::assertSame($pdo, $db->getPdo());
                self::assertFalse($pdo->inTransaction());
                self::assertNull($db->scalar("SELECT pg_catalog.to_regnamespace('ai_pxm')", [], false));
                $this->expectException(\LogicException::class);
                $this->expectExceptionMessage('active host migration connection');
                (new HostMigrationTransaction('tenant_direct', 'ai_pxm'))->connection($manager);
            });
        } finally {
            try {
                if (isset($manager)) {
                    $manager->purge('tenant_direct');
                }
                $provisioner->drop($database, $database);
            } finally {
                \Illuminate\Foundation\Bootstrap\HandleExceptions::flushState($this);
            }
        }
    }

    #[Group('pg-integration')]
    public function test_postgres_signs_and_binds_the_runtime_marker_without_making_its_projections_writable(): void
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $database = 'flexcrm_test_'.$guard->runId().'_tpl_v31';
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $username = self::env('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $admin = new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'), $username, $password);
        $provisioner = new GuardedPostgresProvisioner($guard, $admin->catalog(), new TestRunJournal($guard));
        $provisioner->create($database);
        try {
            $pdo = (new PostgresAdmin($host, $port, $database, $username, $password))->catalog()->pdo();
            self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
            $original = [
                'protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres', 'resource_ref' => 'template:template_flexcrm_v31',
                'incarnation' => '0195a1b2-c3d4-7e8f-9012-3456789abcde', 'recovery_generation' => str_repeat('1', 32),
            ];
            StagingTenantCatalogInitializer::createBinding($pdo, $original, signed: true);
            $grants = new ProvisioningGrants();
            $pdo->exec('ALTER TABLE public.tenant_binding OWNER TO crm_core_owner');
            $pdo->exec('ALTER TABLE public.tenant_binding OWNER TO cp_owner');
            $calc = new SignedSchemaDigestCalculator();
            $before = $calc->computeDigestHex($pdo);
            $tableAcl = $pdo->query("SELECT relacl::text FROM pg_class WHERE oid = 'public.tenant_binding'::regclass")->fetchColumn();
            self::assertFalse($pdo->query("SELECT has_column_privilege('crm_core_owner','public.tenant_binding','incarnation','SELECT')")->fetchColumn());
            foreach (['cp_owner', 'crm_core_maintenance'] as $role) {
                $pdo->exec("GRANT CREATE ON SCHEMA public TO {$role}");
                try {
                    $grants->applyTenantBindingReaderGrants($pdo, $database, $original);
                    self::fail('Pre-existing CREATE must not be used or revoked.');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('CREATE privileges', $error->getMessage());
                }
                self::assertTrue($pdo->query("SELECT has_schema_privilege('{$role}', 'public', 'CREATE')")->fetchColumn());
                self::assertNull($pdo->query("SELECT to_regprocedure('public.hold_tenant_binding_v1()')")->fetchColumn());
                $pdo->exec("REVOKE CREATE ON SCHEMA public FROM {$role}");
            }
            $grants->applyCanonicalGrants($pdo, 'template', $original);
            $after = $calc->computeDigestHex($pdo);
            self::assertNotSame($before, $after);
            $oid = $pdo->query("SELECT 'public.hold_tenant_binding_v1()'::regprocedure::oid")->fetchColumn();
            self::assertFalse($pdo->query("SELECT has_schema_privilege('cp_owner', 'public', 'CREATE')")->fetchColumn());
            $grants->applyCanonicalGrants($pdo, 'template', $original);
            self::assertSame($after, $calc->computeDigestHex($pdo));
            self::assertSame($oid, $pdo->query("SELECT 'public.hold_tenant_binding_v1()'::regprocedure::oid")->fetchColumn());
            self::assertSame($tableAcl, $pdo->query("SELECT relacl::text FROM pg_class WHERE oid = 'public.tenant_binding'::regclass")->fetchColumn());
            foreach (['crm_core_owner', 'feed_owner'] as $owner) {
                $read = $pdo->prepare(<<<'SQL'
                    SELECT attname FROM pg_attribute WHERE attrelid = 'public.tenant_binding'::regclass
                       AND attnum > 0 AND NOT attisdropped AND has_column_privilege(?, attrelid, attnum, 'SELECT') ORDER BY attname
                    SQL);
                $read->execute([$owner]);
                self::assertSame(['incarnation', 'owner_id', 'protocol', 'recovery_generation', 'resource_ref', 'singleton'],
                    $read->fetchAll(PDO::FETCH_COLUMN));
            }
            $projections = $pdo->query("SELECT attname FROM pg_attribute WHERE attrelid = 'public.tenant_binding'::regclass
                AND attgenerated = 's' ORDER BY attname")->fetchAll(PDO::FETCH_COLUMN);
            self::assertSame(['account_id', 'binding_id', 'plane_kind'], $projections);
            $keypair = sodium_crypto_sign_keypair();
            $encode = static fn (string $key): string => sodium_bin2base64($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $signed = $calc->computeAndSign($pdo, [
                'key_id' => 'template-test', 'secret_key_base64url' => $encode(sodium_crypto_sign_secretkey($keypair)),
            ], $original['resource_ref'], 31);
            self::assertSame($signed['schema_digest'], $calc->computeDigestHex($pdo));
            self::assertSame($original['incarnation'], $pdo->query('SELECT incarnation FROM public.tenant_binding')->fetchColumn());
            $account = '0195a1b2-c3d4-7e8f-9012-3456789abcd0';
            $keys = [$signed['signing_kid'] => $encode(sodium_crypto_sign_publickey($keypair))];
            self::assertBindingHoldCatalog($pdo, $signed['schema_digest']);
            $previous = null;
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $calc->verifyAndBindAccountClone($pdo, $account, $signed['schema_digest'], 31, $signed['signature'], $signed['signing_kid'], $keys);
                $row = $pdo->query('SELECT * FROM public.tenant_binding')->fetch(PDO::FETCH_ASSOC);
                self::assertSame(1, (int) $row['binding_id']);
                self::assertSame($account, $row['account_id']);
                self::assertSame('account:'.$account, $row['resource_ref']);
                self::assertSame('tenant_data', $row['plane_kind']);
                self::assertSame($signed['schema_digest'], $row['schema_digest']);
                self::assertNotSame($original['incarnation'], $row['incarnation']);
                self::assertNotSame($original['recovery_generation'], $row['recovery_generation']);
                if ($previous !== null) {
                    self::assertSame($previous, $row);
                }
                $previous = $row;
            }
            try {
                $calc->verifyAndBindAccountClone($pdo, $original['incarnation'], $signed['schema_digest'], 31, $signed['signature'], $signed['signing_kid'], $keys);
                self::fail('An account-bound clone was rebound to another account.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('does not carry the signed template binding', $exception->getMessage());
            }

            $verify = static function () use ($pdo): array {
                $report = (new CatalogVerifier())->verify($pdo, 'account');

                return array_column($report['assertions'], 'violations', 'gate')['V3'];
            };
            self::assertNotContains('wrong_public_binding_shape', $verify());
            self::assertNotContains('invalid_tenant_binding_row_cardinality_or_values', $verify());
            $pdo->exec('ALTER TABLE public.tenant_binding ALTER COLUMN account_id DROP EXPRESSION');
            self::assertContains('wrong_public_binding_shape', $verify());
        } finally {
            unset($verify, $pdo);
            $provisioner->drop($database, $database);
        }
    }

    private static function assertBindingHoldCatalog(PDO $pdo, string $signedDigest): void
    {
        $v3 = static function (string $target) use ($pdo): array {
            $central = (new CentralCatalogVerifier())->verifyAll($pdo, $target);
            $tools = (new CatalogVerifier())->verify($pdo, $target);

            return [$central['gates']['V3'], array_column($tools['assertions'], 'violations', 'gate')['V3']];
        };
        $denied = ['forbidden_public_function:hold_tenant_binding_v1', 'public_function:hold_tenant_binding_v1'];
        self::assertSame([[], []], $v3('template'));
        foreach ($v3('control') as $index => $violations) {
            self::assertContains($denied[$index], $violations);
        }

        $function = 'public.hold_tenant_binding_v1()';
        foreach ([
            "ALTER FUNCTION {$function} SECURITY INVOKER",
            "ALTER FUNCTION {$function} STABLE",
            "ALTER FUNCTION {$function} PARALLEL SAFE",
            "ALTER FUNCTION {$function} SET search_path = pg_catalog, public, pg_temp",
            "ALTER FUNCTION {$function} SET statement_timeout = '1s'",
            "ALTER FUNCTION {$function} OWNER TO crm_core_owner",
            "GRANT EXECUTE ON FUNCTION {$function} TO PUBLIC",
            "GRANT EXECUTE ON FUNCTION {$function} TO crm_core_runtime",
            "GRANT EXECUTE ON FUNCTION {$function} TO crm_core_maintenance WITH GRANT OPTION",
            "REVOKE EXECUTE ON FUNCTION {$function} FROM crm_core_maintenance",
            "CREATE OR REPLACE FUNCTION {$function} RETURNS void LANGUAGE plpgsql SECURITY DEFINER
                SET search_path = pg_catalog, pg_temp AS 'BEGIN NULL; END'",
            "CREATE FUNCTION public.hold_tenant_binding_v1(int) RETURNS void LANGUAGE plpgsql AS 'BEGIN NULL; END'",
            "CREATE PROCEDURE public.other() LANGUAGE plpgsql AS 'BEGIN NULL; END'",
            'GRANT CREATE ON SCHEMA public TO crm_core_maintenance',
            'GRANT CREATE ON SCHEMA public TO cp_owner',
            'GRANT CREATE ON SCHEMA public TO PUBLIC',
            'GRANT CREATE ON SCHEMA public TO feed_owner; GRANT feed_owner TO crm_core_maintenance WITH INHERIT FALSE, SET TRUE',
            'GRANT MAINTAIN ON public.tenant_binding TO crm_core_maintenance',
            'GRANT UPDATE (incarnation) ON public.tenant_binding TO crm_core_maintenance',
            "DROP FUNCTION {$function}",
        ] as $mutation) {
            $pdo->beginTransaction();
            try {
                $pdo->exec($mutation);
                if ($mutation === "DROP FUNCTION {$function}") {
                    // Older signed templates do not have this function. The new target still requires it.
                    self::assertSame([[], []], $v3('template'));
                    self::assertNotSame($signedDigest, (new SignedSchemaDigestCalculator())->computeDigestHex($pdo));
                } else {
                    foreach ($v3('template') as $index => $violations) {
                        self::assertContains($denied[$index], $violations, $mutation);
                    }
                }
                try {
                    ProvisioningGrants::verifyTenantBindingReaderGrants($pdo);
                    self::fail("Invalid binding lock accepted after {$mutation}.");
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('binding lock', $error->getMessage());
                }
            } finally {
                $pdo->rollBack();
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->exec('SET LOCAL ROLE crm_core_maintenance');
            $pdo->exec("SELECT {$function}");
            self::fail('SET ROLE cannot substitute for the maintenance login.');
        } catch (\PDOException $error) {
            self::assertSame('42501', $error->getCode());
            self::assertStringContainsString('Unexpected tenant binding caller', $error->getMessage());
        } finally {
            $pdo->rollBack();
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
