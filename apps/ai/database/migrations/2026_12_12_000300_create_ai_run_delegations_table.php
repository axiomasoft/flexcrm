<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E10.4 `ai.v_ai_run_delegations` (`TTL <= 900s`, `host_scope_hash`, `policy_epoch_at_issue`)
 * and `WITH (security_invoker = true)` active-delegation view (`S07`/`S08`).
 */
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
            CREATE TABLE IF NOT EXISTS ai.v_ai_run_delegations (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid,
                company_id uuid NOT NULL,
                run_id uuid NOT NULL UNIQUE,
                run_kind text NOT NULL CHECK (run_kind <> ''),
                actor_id uuid NOT NULL,
                identity_id uuid NOT NULL,
                active_role_id uuid NOT NULL,
                policy_epoch bigint NOT NULL CHECK (policy_epoch >= 0),
                policy_epoch_at_issue bigint NOT NULL DEFAULT 0 CHECK (policy_epoch_at_issue >= 0),
                tariff_epoch bigint NOT NULL CHECK (tariff_epoch >= 0),
                host_scope_hash char(64) NOT NULL DEFAULT repeat('0', 64) CHECK (host_scope_hash ~ '^[0-9a-f]{64}$'),
                allowed_tool_scope_hash char(64) NOT NULL CHECK (allowed_tool_scope_hash ~ '^[0-9a-f]{64}$'),
                secret_sha256 bytea NOT NULL CHECK (octet_length(secret_sha256) = 32),
                max_uses smallint NOT NULL CHECK (max_uses BETWEEN 1 AND 16),
                uses_count smallint NOT NULL DEFAULT 0 CHECK (uses_count BETWEEN 0 AND max_uses),
                revoked_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                expires_at timestamptz NOT NULL,
                CHECK (expires_at > created_at AND expires_at <= created_at + INTERVAL '900 seconds')
            );

            ALTER TABLE ai.v_ai_run_delegations ADD COLUMN IF NOT EXISTS account_id uuid;
            ALTER TABLE ai.v_ai_run_delegations ADD COLUMN IF NOT EXISTS host_scope_hash char(64) NOT NULL DEFAULT repeat('0', 64);
            ALTER TABLE ai.v_ai_run_delegations ADD COLUMN IF NOT EXISTS policy_epoch_at_issue bigint NOT NULL DEFAULT 0;

            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_constraint
                    WHERE conname = 'v_ai_run_delegations_host_scope_hash_chk'
                ) THEN
                    ALTER TABLE ai.v_ai_run_delegations
                        ADD CONSTRAINT v_ai_run_delegations_host_scope_hash_chk
                        CHECK (host_scope_hash ~ '^[0-9a-f]{64}$');
                END IF;
            END
            $$;

            CREATE INDEX IF NOT EXISTS ai_run_delegations_company_idx
                ON ai.v_ai_run_delegations (company_id, run_id);
            CREATE INDEX IF NOT EXISTS ai_run_delegations_scope_idx
                ON ai.v_ai_run_delegations (company_id, host_scope_hash, policy_epoch_at_issue)
                WHERE revoked_at IS NULL;

            CREATE OR REPLACE VIEW ai.v_ai_active_run_delegations
                WITH (security_invoker = true) AS
            SELECT
                id,
                account_id,
                company_id,
                run_id,
                run_kind,
                actor_id,
                identity_id,
                active_role_id,
                policy_epoch,
                policy_epoch_at_issue,
                tariff_epoch,
                host_scope_hash,
                allowed_tool_scope_hash,
                max_uses,
                uses_count,
                created_at,
                expires_at
            FROM ai.v_ai_run_delegations
            WHERE revoked_at IS NULL
              AND expires_at > pg_catalog.clock_timestamp()
              AND expires_at <= created_at + INTERVAL '900 seconds';

            GRANT SELECT ON TABLE ai.v_ai_active_run_delegations TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            SQL;

        foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
            $db->unprepared(sprintf(
                'DROP POLICY IF EXISTS "v_ai_run_delegations_%s" ON "ai"."v_ai_run_delegations";',
                $suffix,
            ));
        }

        $rls->forTable('v_ai_run_delegations')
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

        $db->unprepared('GRANT SELECT ON TABLE ai.v_ai_run_delegations TO flexcrm_archiver, flexcrm_replicator;');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            DROP VIEW IF EXISTS ai.v_ai_active_run_delegations;
            DROP INDEX IF EXISTS ai.ai_run_delegations_scope_idx;
            ALTER TABLE ai.v_ai_run_delegations DROP CONSTRAINT IF EXISTS v_ai_run_delegations_host_scope_hash_chk;
            ALTER TABLE ai.v_ai_run_delegations DROP COLUMN IF EXISTS policy_epoch_at_issue;
            ALTER TABLE ai.v_ai_run_delegations DROP COLUMN IF EXISTS host_scope_hash;
            SQL);
    }
};
