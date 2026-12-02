<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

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
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai TO ai_gateway_runtime, ai_gateway_worker, flexcrm_archiver, flexcrm_replicator;
            CREATE TABLE ai.ai_llm_dispatch_guards (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL,
                run_id uuid NOT NULL,
                attempt_key varchar(96) NOT NULL,
                cllm_metering_record_id uuid NOT NULL,
                tariffler_reservation_id uuid NOT NULL,
                dispatch_state text NOT NULL CHECK (dispatch_state IN
                    ('authorized', 'dispatching', 'settled', 'unknown', 'aborted_replayed', 'denied')),
                provider_job_id text,
                last_replayed_at timestamptz,
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (company_id, attempt_key)
            );
            CREATE INDEX ai_llm_dispatch_reconciliation_idx ON ai.ai_llm_dispatch_guards (company_id, updated_at)
                WHERE dispatch_state IN ('dispatching', 'unknown', 'aborted_replayed');
            ALTER TABLE ai.ai_llm_dispatch_guards ENABLE ROW LEVEL SECURITY;
            ALTER TABLE ai.ai_llm_dispatch_guards FORCE ROW LEVEL SECURITY;
            SQL);
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
            SQL;
        $db->unprepared(<<<SQL
            CREATE POLICY dispatch_select ON ai.ai_llm_dispatch_guards FOR SELECT TO ai_gateway_runtime, ai_gateway_worker USING ({$scope});
            CREATE POLICY dispatch_insert ON ai.ai_llm_dispatch_guards FOR INSERT TO ai_gateway_runtime, ai_gateway_worker WITH CHECK ({$scope});
            CREATE POLICY dispatch_update ON ai.ai_llm_dispatch_guards FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY dispatch_delete ON ai.ai_llm_dispatch_guards FOR DELETE TO ai_gateway_runtime, ai_gateway_worker USING ({$scope});
            GRANT SELECT, INSERT, UPDATE ON ai.ai_llm_dispatch_guards TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON ai.ai_llm_dispatch_guards TO flexcrm_archiver, flexcrm_replicator;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $db->unprepared('DROP TABLE ai.ai_llm_dispatch_guards; RESET ROLE;');
    }

    private function enter(Connection $db): void
    {
        $pattern = '^(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$';
        if (!$db->pretending() && ($db->transactionLevel() < 1 || $db->scalar(<<<'SQL'
            SELECT current_database() ~ ? AND current_database() = ?
                AND session_user = 'ai_gateway_migrator' AND current_setting('server_version_num')::int / 10000 = 19
                AND to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$pattern, $db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('Dispatch guard migrations require a bound PostgreSQL 19 tenant database and ai_gateway_migrator.');
        }
        $db->unprepared("SET LOCAL ROLE ai_gateway_owner; SET LOCAL search_path = ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
    }
};
