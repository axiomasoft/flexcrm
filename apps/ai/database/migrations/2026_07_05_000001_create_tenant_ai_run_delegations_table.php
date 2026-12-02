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
        $db = $this->enter('ai');
        $db->unprepared(<<<'SQL'
            CREATE TABLE ai.v_ai_run_delegations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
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
                created_at timestamptz NOT NULL DEFAULT now(),
                expires_at timestamptz NOT NULL,
                CHECK (expires_at > created_at AND expires_at <= created_at + INTERVAL '900 seconds')
            );
            CREATE INDEX ai_run_delegation_actor ON ai.v_ai_run_delegations (company_id, actor_id, active_role_id)
                WHERE revoked_at IS NULL;
            ALTER TABLE ai.ai_stream_events ADD COLUMN office_source_seq bigint CHECK (office_source_seq > 0);
            ALTER TABLE ai.ai_stream_events ADD UNIQUE (company_id, session_id, office_source_seq);
            ALTER TABLE ai.ai_stream_events ALTER COLUMN seq_id DROP DEFAULT;
            CREATE FUNCTION ai.allocate_stream_cursor() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                PERFORM pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(
                    'ai.stream:' || NEW.company_id::text || ':' || NEW.session_id::text, 0));
                NEW.seq_id := pg_catalog.nextval('ai.ai_stream_events_cursor');
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER allocate_stream_cursor BEFORE INSERT ON ai.ai_stream_events
                FOR EACH ROW EXECUTE FUNCTION ai.allocate_stream_cursor();
            SQL);
        $this->protect($db, 'ai.v_ai_run_delegations', <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
            SQL, 'SELECT, INSERT, UPDATE');
        $db->unprepared('RESET ROLE');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->enter('ai', rollback: true);
        $db->unprepared(<<<'SQL'
            DROP TRIGGER allocate_stream_cursor ON ai.ai_stream_events;
            DROP FUNCTION ai.allocate_stream_cursor();
            ALTER TABLE ai.ai_stream_events ALTER COLUMN seq_id SET DEFAULT nextval('ai.ai_stream_events_cursor');
            ALTER TABLE ai.ai_stream_events DROP COLUMN office_source_seq;
            DROP TABLE ai.v_ai_run_delegations;
            RESET ROLE;
            SQL);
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
