<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use BilliumRlsPolicies;
use BilliumRuntimeGrants;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/apps/central/database/migrations/2026_01_01_000020_create_control_plane_billing_billium_tables_and_rls.php';

abstract class BilliumDatabaseTestCase extends TestCase
{
    final protected function connect(string $role): PDO
    {
        $config = TestGuardConfig::forPrefix('flexcrm');
        $host = $this->requiredEnv('FLEXCRM_DB_CONTROL_HOST');
        $port = $this->requiredEnv('FLEXCRM_DB_CONTROL_PORT');
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $config->assertEnvironmentAndHost($host);
        self::assertSame('cp', $config->kind($database, $config->runId()));
        self::assertMatchesRegularExpression('/\A[0-9]{1,5}\z/', $port);
        $password = $role === 'cp_migrator'
            ? $this->requiredEnv('FLEXCRM_DB_CONTROL_PASSWORD')
            : $this->requiredEnv('FLEXCRM_DB_PASSWORD_'.strtoupper($role));
        $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", $role, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);
        PostgresIdentity::verify($pdo, $database, $role, restricted: true);
        self::assertSame(19, intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000));
        (new TestResourceGuard($config, new PostgresCatalog($host, static fn (): PDO => $pdo)))
            ->assertOwnedDestructiveTarget($database);
        $pdo->exec("SET search_path = billing, ext, pg_temp; SET lock_timeout = '2s'; SET statement_timeout = '10s'");

        return $pdo;
    }

    final protected function owner(): PostgresConnection
    {
        $pdo = $this->connect('cp_migrator');
        $pdo->exec('SET ROLE cp_owner');

        return new PostgresConnection($pdo, (string) $pdo->query('SELECT current_database()')->fetchColumn());
    }

    private function requiredEnv(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, "Required PostgreSQL test setting {$name}");
        self::assertNotSame('', $value, "Required PostgreSQL test setting {$name}");

        return $value;
    }
}

#[Group('postgres')]
final class BilliumSchemaAndPrivilegeAuditTest extends BilliumDatabaseTestCase
{
    public function test_live_catalog_has_every_scoped_billium_table_and_no_public_objects(): void
    {
        $db = $this->owner();
        $tables = $db->select(<<<'SQL'
            SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity,
                   pg_catalog.pg_get_userbyid(c.relowner) AS owner, p.roles,
                   CASE
                       WHEN p.cmd = 'SELECT' AND p.qual = 'true' THEN 'D4'
                       WHEN p.cmd <> 'ALL' OR p.qual IS DISTINCT FROM p.with_check THEN 'invalid'
                       WHEN p.qual LIKE '%sha256%' AND p.qual LIKE '%billium.intent_owner_namespace%' THEN 'D2b'
                       WHEN p.qual LIKE '%source_scope%installationRef%' THEN 'D2a'
                       WHEN p.qual LIKE '%EXISTS%' THEN 'D3'
                       WHEN p.qual LIKE '%billium.installation_ref%' AND p.qual LIKE '%billium.seller_ref%' THEN 'A'
                       WHEN p.qual LIKE '%billium.environment%' AND p.qual LIKE '%billium.seller_ref%' THEN 'B'
                       WHEN p.qual LIKE '%billium.installation_ref%' THEN 'C'
                       WHEN p.qual LIKE '%billium.seller_ref%' THEN 'D1'
                       ELSE 'invalid'
                   END AS policy_group
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              LEFT JOIN pg_catalog.pg_policies p ON p.schemaname = n.nspname AND p.tablename = c.relname
             WHERE n.nspname = 'billing' AND c.relkind IN ('r', 'p') AND left(c.relname, 8) = 'billium_'
            SQL);
        self::assertCount(152, $tables);
        $mapped = [];
        foreach ($tables as $table) {
            self::assertTrue($table->relrowsecurity, $table->relname);
            self::assertFalse($table->relforcerowsecurity, $table->relname);
            self::assertSame('cp_owner', $table->owner);
            self::assertEqualsCanonicalizing(BilliumRuntimeGrants::ROLES, explode(',', trim($table->roles, '{}')));
            $mapped[$table->policy_group][] = $table->relname;
        }
        self::assertEquals(BilliumRlsPolicies::GROUP_COUNTS, array_map(count(...), $mapped));
        foreach (BilliumRlsPolicies::groups() as $group => $expected) {
            self::assertEqualsCanonicalizing($expected, $mapped[$group]);
        }
        self::assertSame(0, $db->scalar(<<<'SQL'
            SELECT
                (SELECT count(*) FROM pg_catalog.pg_class WHERE relnamespace = 'public'::regnamespace
                    AND left(relname, 8) = 'billium_')
                + (SELECT count(*) FROM pg_catalog.pg_proc WHERE pronamespace = 'public'::regnamespace
                    AND left(proname, 8) = 'billium_')
            SQL));
        self::assertTrue($db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM pg_catalog.pg_attribute a
                JOIN pg_catalog.pg_index i ON i.indrelid = a.attrelid AND i.indisprimary
                WHERE a.attrelid = 'billing.billium_document_legal'::regclass AND a.attname = 'id'
                  AND a.atttypid = 'bigint'::regtype AND a.attidentity = 'a'
                  AND i.indnkeyatts = 1 AND i.indkey[0] = a.attnum
            )
            SQL));
    }

    public function test_both_billing_roles_have_the_pinned_ledger_routine_acl(): void
    {
        $db = $this->owner();
        BilliumRuntimeGrants::assertEffectiveLedgerGrants($db);
        $rows = $db->select(<<<'SQL'
            SELECT p.proname, p.prosecdef, p.proconfig::text AS config, pg_catalog.pg_get_userbyid(p.proowner) AS owner,
                   pg_catalog.has_function_privilege('cp_runtime', p.oid, 'EXECUTE') AS runtime,
                   pg_catalog.has_function_privilege('cp_worker', p.oid, 'EXECUTE') AS worker,
                   EXISTS (SELECT FROM pg_catalog.aclexplode(coalesce(p.proacl, pg_catalog.acldefault('f', p.proowner))) a
                     WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE') AS public
              FROM pg_catalog.pg_proc p
             WHERE p.pronamespace = 'billing'::regnamespace AND p.proname = ANY(?::text[])
            SQL, ['{'.implode(',', [...BilliumRuntimeGrants::ROUTINES, ...BilliumRuntimeGrants::PRIVATE_ROUTINES]).'}']);
        self::assertCount(45, $rows);
        $publicRoutines = [];
        foreach ($rows as $row) {
            self::assertFalse($row->public, $row->proname);
            if (in_array($row->proname, BilliumRuntimeGrants::ROUTINES, true)) {
                $publicRoutines[] = $row->proname;
                self::assertSame('cp_owner', $row->owner);
                self::assertTrue($row->prosecdef);
                self::assertSame('{"search_path=pg_catalog, billing, pg_temp"}', $row->config);
                self::assertTrue($row->runtime && $row->worker, $row->proname);
            } else {
                self::assertFalse($row->runtime || $row->worker, $row->proname);
            }
        }
        self::assertEqualsCanonicalizing(BilliumRuntimeGrants::ROUTINES, $publicRoutines);
        foreach (BilliumRuntimeGrants::ROLES as $role) {
            self::assertFalse($db->scalar(
                "SELECT pg_catalog.has_table_privilege(?, 'billing.billium_feed_bootstrap_pin_auth', 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE')",
                [$role],
            ));
        }
    }

    public function test_reconciliation_children_reference_the_scoped_run(): void
    {
        $db = $this->owner();
        $foreignKeys = $db->select(<<<'SQL'
            SELECT child.relname AS child, parent.relname AS parent,
                   ARRAY(SELECT a.attname FROM unnest(fk.conkey) WITH ORDINALITY AS k(num, position)
                         JOIN pg_catalog.pg_attribute a ON a.attrelid = fk.conrelid AND a.attnum = k.num
                         ORDER BY k.position)::text AS child_columns,
                   ARRAY(SELECT a.attname FROM unnest(fk.confkey) WITH ORDINALITY AS k(num, position)
                         JOIN pg_catalog.pg_attribute a ON a.attrelid = fk.confrelid AND a.attnum = k.num
                         ORDER BY k.position)::text AS parent_columns
              FROM pg_catalog.pg_constraint fk
              JOIN pg_catalog.pg_class child ON child.oid = fk.conrelid
              JOIN pg_catalog.pg_class parent ON parent.oid = fk.confrelid
             WHERE fk.contype = 'f' AND fk.convalidated
               AND child.relnamespace = 'billing'::regnamespace
               AND parent.relnamespace = 'billing'::regnamespace
               AND child.relname IN ('billium_execution_recon_binding', 'billium_execution_recon_page', 'billium_execution_recon_item')
            SQL);
        $links = array_map(static fn (object $key): array => (array) $key, $foreignKeys);
        self::assertContains([
            'child' => 'billium_execution_recon_binding', 'parent' => 'billium_execution_reconciliation_run',
            'child_columns' => '{run_id}', 'parent_columns' => '{id}',
        ], $links);
        self::assertContains([
            'child' => 'billium_execution_recon_page', 'parent' => 'billium_execution_recon_binding',
            'child_columns' => '{run_id}', 'parent_columns' => '{run_id}',
        ], $links);
        self::assertContains([
            'child' => 'billium_execution_recon_item', 'parent' => 'billium_execution_recon_page',
            'child_columns' => '{run_id,page_no}', 'parent_columns' => '{run_id,page_no}',
        ], $links);

        $dependencies = $db->select(<<<'SQL'
            SELECT DISTINCT child.relname AS child, parent.relname AS parent
              FROM pg_catalog.pg_policy p
              JOIN pg_catalog.pg_class child ON child.oid = p.polrelid
              JOIN pg_catalog.pg_depend d ON d.classid = 'pg_catalog.pg_policy'::regclass AND d.objid = p.oid
              JOIN pg_catalog.pg_class parent ON d.refclassid = 'pg_catalog.pg_class'::regclass AND d.refobjid = parent.oid
             WHERE child.relnamespace = 'billing'::regnamespace AND child.oid <> parent.oid
               AND child.relname IN ('billium_execution_recon_page', 'billium_execution_recon_item')
            SQL);
        self::assertEqualsCanonicalizing([
            ['child' => 'billium_execution_recon_page', 'parent' => 'billium_execution_reconciliation_run'],
            ['child' => 'billium_execution_recon_item', 'parent' => 'billium_execution_reconciliation_run'],
        ], array_map(static fn (object $dependency): array => (array) $dependency, $dependencies));
    }

    public function test_reapplying_the_migration_acl_yields_the_same_catalog_snapshot(): void
    {
        $db = $this->owner();
        $db->beginTransaction();
        try {
            BilliumRuntimeGrants::apply($db);
            $first = $this->snapshot($db);
            BilliumRuntimeGrants::apply($db);
            self::assertSame($first, $this->snapshot($db));
        } finally {
            $db->rollBack();
        }
    }

    private function snapshot(Connection $db): string
    {
        return json_encode($db->select(<<<'SQL'
            SELECT 'relation' AS kind, c.oid, c.relacl::text AS acl
              FROM pg_catalog.pg_class c WHERE c.relnamespace = 'billing'::regnamespace
            UNION ALL
            SELECT 'column:' || a.attnum, a.attrelid, a.attacl::text
              FROM pg_catalog.pg_attribute a JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
             WHERE c.relnamespace = 'billing'::regnamespace AND a.attnum > 0 AND NOT a.attisdropped
            UNION ALL
            SELECT 'routine', p.oid, p.proacl::text FROM pg_catalog.pg_proc p WHERE p.pronamespace = 'billing'::regnamespace
            ORDER BY 1, 2
            SQL), JSON_THROW_ON_ERROR);
    }
}
