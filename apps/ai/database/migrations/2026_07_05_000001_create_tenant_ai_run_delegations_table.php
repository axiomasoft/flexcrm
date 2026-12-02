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
            CREATE TABLE ai.v_ai_run_delegations (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                run_id uuid NOT NULL UNIQUE,
                run_kind text NOT NULL CHECK (run_kind <> ''),
                actor_id uuid NOT NULL,
                identity_id uuid NOT NULL,
                active_role_id uuid NOT NULL,
                policy_epoch bigint NOT NULL CHECK (policy_epoch >= 0),
                tariff_epoch bigint NOT NULL CHECK (tariff_epoch >= 0),
                allowed_tool_scope_hash char(64) NOT NULL CHECK (allowed_tool_scope_hash ~ '^[0-9a-f]{64}$'),
                secret_sha256 bytea NOT NULL CHECK (octet_length(secret_sha256) = 32),
                max_uses smallint NOT NULL CHECK (max_uses BETWEEN 1 AND 16),
                uses_count smallint NOT NULL DEFAULT 0 CHECK (uses_count BETWEEN 0 AND max_uses),
                revoked_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                expires_at timestamptz NOT NULL,
                CHECK (expires_at > created_at AND expires_at <= created_at + INTERVAL '900 seconds')
            );
            CREATE INDEX ai_run_delegations_company_idx ON ai.v_ai_run_delegations (company_id, run_id);
            CREATE INDEX ai_run_delegation_actor ON ai.v_ai_run_delegations (company_id, actor_id, active_role_id)
                WHERE revoked_at IS NULL;

            ALTER TABLE ai.ai_stream_events ADD COLUMN office_source_seq bigint CHECK (office_source_seq > 0);
            ALTER TABLE ai.ai_stream_events ADD UNIQUE (company_id, session_id, office_source_seq);
            ALTER TABLE ai.ai_stream_events ALTER COLUMN seq_id DROP DEFAULT;

            CREATE FUNCTION ai.allocate_stream_cursor() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(
                    'ai.stream:' || NEW.company_id::text || ':' || NEW.session_id::text, 7101));
                NEW.seq_id := pg_catalog.nextval('ai.ai_stream_events_cursor');
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION ai.allocate_stream_cursor() FROM PUBLIC;
            CREATE TRIGGER allocate_stream_cursor BEFORE INSERT ON ai.ai_stream_events
                FOR EACH ROW EXECUTE FUNCTION ai.allocate_stream_cursor();
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            SQL;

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
            DROP TRIGGER IF EXISTS allocate_stream_cursor ON ai.ai_stream_events;
            DROP FUNCTION IF EXISTS ai.allocate_stream_cursor();
            ALTER TABLE ai.ai_stream_events ALTER COLUMN seq_id SET DEFAULT pg_catalog.nextval('ai.ai_stream_events_cursor');
            ALTER TABLE ai.ai_stream_events DROP COLUMN IF EXISTS office_source_seq;
            DROP TABLE IF EXISTS ai.v_ai_run_delegations;
            SQL);
    }
};
