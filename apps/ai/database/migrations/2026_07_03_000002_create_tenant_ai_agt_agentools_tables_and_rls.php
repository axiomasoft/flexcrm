<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'ai';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'ai_gateway_owner';
    }

    protected function targetSchema(): string
    {
        return 'ai_agt';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $path = __DIR__.'/../../../../modules/ai/AgentRuntime/src/Infrastructure/Database/agentools-postgres-0.1.0.sql';
        $ddl = file_get_contents($path);
        if ($ddl === false || $ddl === '') {
            throw new RuntimeException('The host-managed AgenTools schema is unavailable.');
        }
        $db = $this->enter('ai_agt');
        $this->createSchema($db, 'ai_agt');
        // pg_catalog precedes this search path implicitly while CREATE targets ai_agt.
        $db->unprepared('SET LOCAL search_path = ai_agt, pg_temp');
        $db->unprepared($ddl);
        $tables = $db->select(<<<'SQL'
            SELECT c.relname, EXISTS (
                SELECT 1 FROM pg_catalog.pg_attribute a
                WHERE a.attrelid = c.oid AND a.attname = 'tenant_id' AND a.attnotnull AND NOT a.attisdropped
                    AND a.atttypid = 'pg_catalog.text'::regtype
            ) AS is_scoped
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'ai_agt' AND c.relkind IN ('r','p')
            ORDER BY c.relname
            SQL, [], false);
        if (!$db->pretending() && count($tables) < 40) {
            throw new RuntimeException('Incomplete AgenTools table inventory.');
        }
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL
            AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))
            SQL;
        foreach ($tables as $table) {
            if ($table->is_scoped !== true || preg_match('/\A[a-z][a-z0-9_]+\z/', $table->relname) !== 1) {
                throw new RuntimeException('AgenTools tables require a non-null text tenant_id.');
            }
            $grants = in_array($table->relname, [
                'confirmation_previews', 'confirmation_proofs', 'agentools_events', 'source_invalidation_receipts',
                'payload_access_audit', 'source_tombstones', 'action_origins',
            ], true) ? 'SELECT, INSERT' : 'SELECT, INSERT, UPDATE';
            if (in_array($table->relname, ['action_current', 'model_cache_entry', 'model_cache_warm'], true)) {
                $grants .= ', DELETE';
            }
            $this->protect($db, 'ai_agt.'.$table->relname, $scope, $grants);
        }
        $db->unprepared('RESET ROLE');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->enter('ai_agt', rollback: true);
        $db->unprepared('DROP SCHEMA ai_agt CASCADE; RESET ROLE;');
    }

    private function enter(string $schema, bool $rollback = false): \Illuminate\Database\Connection
    {
        $db = \Illuminate\Support\Facades\DB::connection($this->getConnection());
        if ($this->withinTransaction === false) {
            $db->unprepared("SET search_path = pg_catalog, {$schema}, ext, pg_temp; SET lock_timeout = '2s'");
        } else {
            $db->unprepared("SET LOCAL search_path = pg_catalog, {$schema}, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        }

        return $db;
    }

    private function createSchema(\Illuminate\Database\Connection $db, string $schema): void
    {
        $db->unprepared(<<<SQL
            CREATE SCHEMA IF NOT EXISTS {$schema} AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA {$schema} FROM PUBLIC;
            GRANT USAGE ON SCHEMA {$schema} TO ai_gateway_runtime, ai_gateway_worker, flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    private function protect(\Illuminate\Database\Connection $db, string $table, string $predicate, string $grants): void
    {
        $db->unprepared(<<<SQL
            ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_select ON {$table} FOR SELECT TO ai_gateway_runtime, ai_gateway_worker USING ({$predicate});
            CREATE POLICY tenant_insert ON {$table} FOR INSERT TO ai_gateway_runtime, ai_gateway_worker WITH CHECK ({$predicate});
            CREATE POLICY tenant_update ON {$table} FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker USING ({$predicate}) WITH CHECK ({$predicate});
            CREATE POLICY tenant_delete ON {$table} FOR DELETE TO ai_gateway_runtime, ai_gateway_worker USING ({$predicate});
            REVOKE ALL ON {$table} FROM PUBLIC, ai_gateway_runtime, ai_gateway_worker;
            GRANT {$grants} ON {$table} TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON {$table} TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }
};
