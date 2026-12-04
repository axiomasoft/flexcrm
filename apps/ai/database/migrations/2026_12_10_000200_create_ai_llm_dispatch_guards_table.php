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

            CREATE TABLE IF NOT EXISTS ai.ai_llm_dispatch_guards (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                run_id uuid NOT NULL,
                dispatch_id uuid,
                attempt_key varchar(96) NOT NULL,
                cllm_metering_record_id uuid NOT NULL,
                tariffler_reservation_id uuid NOT NULL,
                dispatch_state text NOT NULL DEFAULT 'dispatching' CHECK (dispatch_state IN
                    ('authorized', 'dispatching', 'settled', 'unknown', 'aborted_replayed', 'denied')),
                guard_state text NOT NULL DEFAULT 'guarded' CHECK (guard_state IN
                    ('guarded', 'released', 'captured')),
                provider_job_id text,
                receipt_sha256 char(64),
                last_replayed_at timestamptz,
                released_at timestamptz,
                captured_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, attempt_key)
            );

            ALTER TABLE ai.ai_llm_dispatch_guards ADD COLUMN IF NOT EXISTS dispatch_id uuid;
            ALTER TABLE ai.ai_llm_dispatch_guards ADD COLUMN IF NOT EXISTS guard_state text NOT NULL DEFAULT 'guarded';
            ALTER TABLE ai.ai_llm_dispatch_guards ADD COLUMN IF NOT EXISTS receipt_sha256 char(64);
            ALTER TABLE ai.ai_llm_dispatch_guards ADD COLUMN IF NOT EXISTS released_at timestamptz;
            ALTER TABLE ai.ai_llm_dispatch_guards ADD COLUMN IF NOT EXISTS captured_at timestamptz;
            ALTER TABLE ai.ai_llm_dispatch_guards ADD COLUMN IF NOT EXISTS created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp();

            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conname = 'ai_llm_dispatch_guards_guard_state_chk'
                ) THEN
                    ALTER TABLE ai.ai_llm_dispatch_guards
                        ADD CONSTRAINT ai_llm_dispatch_guards_guard_state_chk
                        CHECK (guard_state IN ('guarded', 'released', 'captured'));
                END IF;
            END
            $$;

            CREATE UNIQUE INDEX IF NOT EXISTS ai_llm_dispatch_guards_company_dispatch_uidx
                ON ai.ai_llm_dispatch_guards (company_id, dispatch_id)
                WHERE dispatch_id IS NOT NULL;

            CREATE INDEX IF NOT EXISTS ai_llm_dispatch_guards_pending_guard_idx
                ON ai.ai_llm_dispatch_guards (company_id, updated_at)
                WHERE guard_state = 'guarded';
            SQL);

        foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
            $db->unprepared(sprintf(
                'DROP POLICY IF EXISTS "dispatch_%s" ON "ai"."ai_llm_dispatch_guards";',
                $suffix,
            ));
        }

        // Strictly uncorrelated InitPlan predicate on flexcrm.active_company_id (`S08`)
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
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
        $db->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS ai.ai_llm_dispatch_guards_pending_guard_idx;
            DROP INDEX IF EXISTS ai.ai_llm_dispatch_guards_company_dispatch_uidx;
            ALTER TABLE ai.ai_llm_dispatch_guards DROP CONSTRAINT IF EXISTS ai_llm_dispatch_guards_guard_state_chk;
            ALTER TABLE ai.ai_llm_dispatch_guards DROP COLUMN IF EXISTS captured_at;
            ALTER TABLE ai.ai_llm_dispatch_guards DROP COLUMN IF EXISTS released_at;
            ALTER TABLE ai.ai_llm_dispatch_guards DROP COLUMN IF EXISTS receipt_sha256;
            ALTER TABLE ai.ai_llm_dispatch_guards DROP COLUMN IF EXISTS guard_state;
            ALTER TABLE ai.ai_llm_dispatch_guards DROP COLUMN IF EXISTS dispatch_id;
            SQL);
    }
};
