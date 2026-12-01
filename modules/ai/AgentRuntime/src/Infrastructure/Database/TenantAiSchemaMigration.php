<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Database;

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TenantAiSchemaMigration extends Migration
{
    protected function enter(string $schema, bool $rollback = false): Connection
    {
        if ($rollback) {
            MigrationDownGuard::assertAllowed($this->getConnection());
        }
        $db = DB::connection($this->getConnection());
        $pattern = '^acc_[0-9a-f]+$';
        $testRun = getenv('FLEXCRM_TEST_RUN_ID');
        if (app()->environment('testing') && is_string($testRun) && preg_match('/\A[0-9a-f]{8}\z/', $testRun)) {
            $pattern = '^acc_([0-9a-f]+|[0-9a-f]{16}_sim_'.$testRun.')$';
        }
        if (!$db->pretending() && ($db->transactionLevel() < 1 || $db->scalar(<<<'SQL'
            SELECT current_database() ~ ? AND current_database() = ?
                AND session_user = 'ai_gateway_migrator'
                AND current_setting('server_version_num')::int / 10000 = 19
                AND to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$pattern, $db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('AgentRuntime migrations require a bound PG19 tenant database and ai_gateway_migrator.');
        }
        $db->unprepared("SET LOCAL ROLE ai_gateway_owner; SET LOCAL search_path = pg_catalog, {$schema}, pg_temp; SET LOCAL lock_timeout = '2s'");

        return $db;
    }

    protected function createSchema(Connection $db, string $schema): void
    {
        $db->unprepared(<<<SQL
            CREATE SCHEMA IF NOT EXISTS {$schema} AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA {$schema} FROM PUBLIC;
            GRANT USAGE ON SCHEMA {$schema} TO ai_gateway_runtime, ai_gateway_worker, flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function protect(Connection $db, string $table, string $predicate, string $grants): void
    {
        $db->unprepared(<<<SQL
            ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_select ON {$table} FOR SELECT USING ({$predicate});
            CREATE POLICY tenant_insert ON {$table} FOR INSERT WITH CHECK ({$predicate});
            CREATE POLICY tenant_update ON {$table} FOR UPDATE USING ({$predicate}) WITH CHECK ({$predicate});
            CREATE POLICY tenant_delete ON {$table} FOR DELETE USING ({$predicate});
            REVOKE ALL ON {$table} FROM PUBLIC, ai_gateway_runtime, ai_gateway_worker;
            GRANT {$grants} ON {$table} TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON {$table} TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }
}
