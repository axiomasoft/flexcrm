<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\ServiceComponentTestCase;
use Illuminate\Database\QueryException;

final class ServiceComponentPrivilegesTest extends ServiceComponentTestCase
{
    public function testRuntimeLoginCannotCreateOrDropTables(): void
    {
        $db = $this->runtimeConnection();
        $table = $db->selectOne(<<<'SQL'
            SELECT pg_catalog.format('%I.%I', n.nspname, c.relname) AS qualified
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind = 'r' AND pg_catalog.pg_get_userbyid(c.relowner) <> current_user
                AND n.nspname <> 'information_schema' AND n.nspname NOT LIKE 'pg\_%'
                AND pg_catalog.has_schema_privilege(n.oid, 'USAGE')
            ORDER BY c.oid LIMIT 1
            SQL, [], false);
        self::assertNotNull($table, 'Provision the acceptance fixture using its migration role.');

        foreach (['CREATE TABLE public.component_acl_probe (id integer)', 'DROP TABLE '.$table->qualified] as $statement) {
            $db->beginTransaction();
            try {
                $db->statement($statement);
                self::fail('Runtime role executed protected DDL.');
            } catch (QueryException $exception) {
                self::assertSame('42501', (string) $exception->getCode());
            } finally {
                $db->rollBack();
            }
        }
    }
}
