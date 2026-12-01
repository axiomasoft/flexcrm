<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Feature;

use FlexCrm\Modules\SaasBilling\Infrastructure\Repositories\BilliumRlsPolicies;
use FlexCrm\Modules\SaasBilling\Infrastructure\Repositories\RuntimeGrants;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/BilliumDatabaseTestCase.php';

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
            self::assertEqualsCanonicalizing(RuntimeGrants::ROLES, explode(',', trim($table->roles, '{}')));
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
        RuntimeGrants::assertEffectiveLedgerGrants($db);
        $rows = $db->select(<<<'SQL'
            SELECT p.proname, p.prosecdef, p.proconfig::text AS config, pg_catalog.pg_get_userbyid(p.proowner) AS owner,
                   pg_catalog.has_function_privilege('cp_runtime', p.oid, 'EXECUTE') AS runtime,
                   pg_catalog.has_function_privilege('cp_worker', p.oid, 'EXECUTE') AS worker,
                   EXISTS (SELECT FROM pg_catalog.aclexplode(coalesce(p.proacl, pg_catalog.acldefault('f', p.proowner))) a
                     WHERE a.grantee = 0 AND a.privilege_type = 'EXECUTE') AS public
              FROM pg_catalog.pg_proc p
             WHERE p.pronamespace = 'billing'::regnamespace AND p.proname = ANY(?::text[])
            SQL, ['{'.implode(',', [...RuntimeGrants::ROUTINES, ...RuntimeGrants::PRIVATE_ROUTINES]).'}']);
        self::assertCount(45, $rows);
        $publicRoutines = [];
        foreach ($rows as $row) {
            self::assertFalse($row->public, $row->proname);
            if (in_array($row->proname, RuntimeGrants::ROUTINES, true)) {
                $publicRoutines[] = $row->proname;
                self::assertSame('cp_owner', $row->owner);
                self::assertTrue($row->prosecdef);
                self::assertSame('{"search_path=pg_catalog, billing, pg_temp"}', $row->config);
                self::assertTrue($row->runtime && $row->worker, $row->proname);
            } else {
                self::assertFalse($row->runtime || $row->worker, $row->proname);
            }
        }
        self::assertEqualsCanonicalizing(RuntimeGrants::ROUTINES, $publicRoutines);
        foreach (RuntimeGrants::ROLES as $role) {
            self::assertFalse($db->scalar(
                "SELECT pg_catalog.has_table_privilege(?, 'billing.billium_feed_bootstrap_pin_auth', 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE')",
                [$role],
            ));
        }
    }

    public function test_reapplying_the_billing_acl_yields_the_same_catalog_snapshot(): void
    {
        $db = $this->owner();
        $db->beginTransaction();
        try {
            RuntimeGrants::apply($db);
            $first = $this->snapshot($db);
            RuntimeGrants::apply($db);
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
