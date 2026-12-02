<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public $withinTransaction = false;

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
        return 'ai_knk';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET ROLE ai_gateway_owner; SET search_path = pg_catalog, ai_knk, ext, pg_temp; SET lock_timeout = '2s'");
        try {
            $db->unprepared(<<<'SQL'
                CREATE SCHEMA IF NOT EXISTS ai_knk AUTHORIZATION ai_gateway_owner;
                REVOKE ALL ON SCHEMA ai_knk FROM PUBLIC;
                GRANT USAGE ON SCHEMA ai_knk TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;
                SQL);

            $schema = file_get_contents(__DIR__.'/../../../../modules/ai/KnowledgeRag/src/Infrastructure/Database/knowkit-0.1.0.sql');
            if ($schema === false || preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m', $schema, $matches) !== 64) {
                throw new RuntimeException('The host KnowKit schema must define 64 tables.');
            }

            $db->unprepared('SET search_path = ai_knk, pg_temp');
            $db->unprepared($schema);
            foreach ($matches[1] as $table) {
                $column = $table === 'tenants' ? 'id' : 'tenant_id';
                $predicate = "{$column} = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.knowkit_tenant_ulid', true), '')::char(26))";
                $rls->forTable($table)
                    ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
                    ->withMaintenanceRole('ai_gateway_maintenance')
                    ->withDenyGuardGuc('flexcrm.account_id')
                    ->readOnlyForRuntime(['ai_gateway_worker'], allowDelete: true)
                    ->withCustomPredicates(
                        select: $predicate,
                        insert: $predicate,
                        updateUsing: $predicate,
                        updateCheck: $predicate,
                        delete: $predicate,
                    )
                    ->applyToTable();
                $db->unprepared("GRANT SELECT ON TABLE ai_knk.{$table} TO flexcrm_archiver, flexcrm_replicator;");
            }
        } finally {
            $db->unprepared('RESET search_path; RESET ROLE;');
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET ROLE ai_gateway_owner; SET search_path = pg_catalog, ai_knk, ext, pg_temp; SET lock_timeout = '2s'");
        try {
            $foreign = $db->scalar(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM pg_constraint AS c
                    JOIN pg_class AS t ON t.oid = c.confrelid
                    JOIN pg_class AS r ON r.oid = c.conrelid
                    WHERE t.relnamespace = 'ai_knk'::regnamespace AND r.relnamespace <> t.relnamespace
                )
                SQL, [], false);
            if ($foreign === true) {
                throw new RuntimeException('Another schema still references ai_knk.');
            }
            $db->unprepared('DROP SCHEMA IF EXISTS ai_knk CASCADE;');
        } finally {
            $db->unprepared('RESET search_path; RESET ROLE;');
        }
    }
};
