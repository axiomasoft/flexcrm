<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Database\TenantAiSchemaMigration;

return new class extends TenantAiSchemaMigration
{
    public function up(): void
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

    public function down(): void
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
};
