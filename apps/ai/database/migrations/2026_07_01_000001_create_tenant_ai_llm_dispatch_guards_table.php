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
        return 'ai';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            CREATE TABLE ai.ai_llm_dispatch_guards (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                run_id uuid NOT NULL,
                attempt_key varchar(96) NOT NULL,
                cllm_metering_record_id uuid NOT NULL,
                tariffler_reservation_id uuid NOT NULL,
                dispatch_state text NOT NULL CHECK (dispatch_state IN
                    ('authorized', 'dispatching', 'settled', 'unknown', 'aborted_replayed', 'denied')),
                provider_job_id text,
                last_replayed_at timestamptz,
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                UNIQUE (company_id, attempt_key)
            );
            CREATE INDEX ai_llm_dispatch_reconciliation_idx ON ai.ai_llm_dispatch_guards (company_id, updated_at)
                WHERE dispatch_state IN ('dispatching', 'unknown', 'aborted_replayed');
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            SQL;

        $rls->forTable('ai_llm_dispatch_guards', 'dispatch')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $scope,
                insert: $scope,
                updateUsing: $scope,
                updateCheck: $scope,
                delete: $scope,
            )
            ->applyToTable();

        $db->unprepared('GRANT SELECT ON TABLE ai.ai_llm_dispatch_guards TO flexcrm_archiver, flexcrm_replicator;');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared('DROP TABLE IF EXISTS ai.ai_llm_dispatch_guards;');
    }
};
