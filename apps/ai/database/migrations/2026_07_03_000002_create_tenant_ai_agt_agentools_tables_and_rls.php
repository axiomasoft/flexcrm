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

        $db->unprepared("SET LOCAL search_path = pg_catalog, ai_agt, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai_agt AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai_agt FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai_agt TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;
            SQL);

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
        if (count($tables) < 40) {
            throw new RuntimeException('Incomplete AgenTools table inventory.');
        }

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL
            AND tenant_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            ))
            SQL;

        $wormTables = [
            'confirmation_previews', 'confirmation_proofs', 'agentools_events', 'source_invalidation_receipts',
            'payload_access_audit', 'source_tombstones', 'action_origins',
        ];
        $deletableTables = ['action_current', 'model_cache_entry', 'model_cache_warm'];

        foreach ($tables as $table) {
            $relname = (string) $table->relname;
            if ($table->is_scoped !== true || preg_match('/\A[a-z][a-z0-9_]+\z/', $relname) !== 1) {
                throw new RuntimeException('AgenTools tables require a non-null text tenant_id.');
            }
            $builder = $rls->forTable($relname)
                ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
                ->withMaintenanceRole('ai_gateway_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete(in_array($relname, $deletableTables, true))
                ->withCustomPredicates(
                    select: $scope,
                    insert: $scope,
                    updateUsing: $scope,
                    updateCheck: $scope,
                    delete: $scope,
                );
            if (in_array($relname, $wormTables, true)) {
                $builder = $builder->appendOnlyWorm();
            }
            $builder->applyToTable();
            $db->unprepared("GRANT SELECT ON TABLE ai_agt.{$relname} TO flexcrm_archiver, flexcrm_replicator;");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai_agt, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared('DROP SCHEMA IF EXISTS ai_agt CASCADE;');
    }
};
