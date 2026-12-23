<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'files'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'office_files_owner'; }
    protected function targetSchema(): string { return 'files'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS files.v_ai_chat_sessions (
                session_id uuid PRIMARY KEY NOT NULL,
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL DEFAULT 'document' CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                owner_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(owner_subject) BETWEEN 1 AND 255),
                resource_id uuid NOT NULL,
                profile_revision varchar(128) NOT NULL DEFAULT 'v1' CHECK (length(profile_revision) BETWEEN 1 AND 128),
                title varchar(160) NOT NULL DEFAULT 'Новый диалог',
                client_request_id varchar(128) NULL,
                selected_provider varchar(64) NULL,
                selected_model varchar(128) NULL,
                consented_recipient varchar(128) NULL,
                provider_conversation_id varchar(255) NULL,
                provider_cleanup_state varchar(32) NULL,
                state varchar(16) NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'archived', 'deleted')),
                last_seq bigint NOT NULL DEFAULT 0 CHECK (last_seq >= 0),
                retention_until timestamptz NOT NULL,
                last_activity_at timestamptz NOT NULL DEFAULT now(),
                deleted_at timestamptz NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (retention_until > created_at)
            );
            CREATE INDEX IF NOT EXISTS v_ai_chat_sessions_doc_scope_idx
                ON files.v_ai_chat_sessions (tenant_id, owner_subject, resource_id, state, last_activity_at DESC, session_id DESC);
            CREATE UNIQUE INDEX IF NOT EXISTS v_ai_chat_sessions_client_req_uidx
                ON files.v_ai_chat_sessions (tenant_id, owner_subject, client_request_id)
                WHERE client_request_id IS NOT NULL;

            CREATE TABLE IF NOT EXISTS files.v_ai_chat_messages (
                session_id uuid NOT NULL REFERENCES files.v_ai_chat_sessions(session_id) ON DELETE CASCADE,
                message_id varchar(128) COLLATE "C" NOT NULL CHECK (octet_length(message_id) BETWEEN 1 AND 128),
                seq bigint NOT NULL CHECK (seq > 0),
                role varchar(16) NOT NULL CHECK (role IN ('user', 'assistant', 'system')),
                author_subject varchar(255) COLLATE "C" NULL,
                run_id uuid NULL,
                body text NOT NULL,
                selection_json jsonb NULL,
                proposal_json jsonb NULL,
                applied_revision_id varchar(128) NULL,
                applied_block_id varchar(128) NULL,
                applied_command_id varchar(128) NULL,
                usage_json jsonb NULL,
                provider varchar(64) NULL,
                model varchar(128) NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (session_id, message_id)
            );
            CREATE INDEX IF NOT EXISTS v_ai_chat_messages_seq_idx
                ON files.v_ai_chat_messages (session_id, seq DESC);

            CREATE TABLE IF NOT EXISTS files.v_ai_chat_rules (
                rule_id uuid PRIMARY KEY NOT NULL,
                session_id uuid NOT NULL REFERENCES files.v_ai_chat_sessions(session_id) ON DELETE CASCADE,
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL DEFAULT 'document' CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                owner_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(owner_subject) BETWEEN 1 AND 255),
                pinned boolean NOT NULL DEFAULT true,
                body text NOT NULL CHECK (length(body) BETWEEN 1 AND 500),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX IF NOT EXISTS v_ai_chat_rules_session_idx
                ON files.v_ai_chat_rules (session_id, created_at, rule_id);

            CREATE TABLE IF NOT EXISTS files.v_ai_chat_summaries (
                session_id uuid PRIMARY KEY NOT NULL REFERENCES files.v_ai_chat_sessions(session_id) ON DELETE CASCADE,
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL DEFAULT 'document' CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                owner_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(owner_subject) BETWEEN 1 AND 255),
                covered_message_count integer NOT NULL DEFAULT 0 CHECK (covered_message_count >= 0),
                summary_text text NOT NULL,
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE files.v_ai_chat_sessions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_sessions FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_messages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_messages FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_rules ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_rules FORCE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_summaries ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_ai_chat_summaries FORCE ROW LEVEL SECURITY;

            DROP POLICY IF EXISTS p_v_ai_chat_sessions_owner ON files.v_ai_chat_sessions;
            CREATE POLICY p_v_ai_chat_sessions_owner ON files.v_ai_chat_sessions
                FOR ALL
                USING (
                    tenant_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))
                    AND tenant_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), ''))
                    AND owner_subject = ('org_user:' || (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')))
                )
                WITH CHECK (
                    tenant_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))
                    AND tenant_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), ''))
                    AND owner_subject = ('org_user:' || (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')))
                );

            DROP POLICY IF EXISTS p_v_ai_chat_rules_owner ON files.v_ai_chat_rules;
            CREATE POLICY p_v_ai_chat_rules_owner ON files.v_ai_chat_rules
                FOR ALL
                USING (
                    tenant_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))
                    AND tenant_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), ''))
                    AND owner_subject = ('org_user:' || (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')))
                )
                WITH CHECK (
                    tenant_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))
                    AND tenant_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), ''))
                    AND owner_subject = ('org_user:' || (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')))
                );

            DROP POLICY IF EXISTS p_v_ai_chat_summaries_owner ON files.v_ai_chat_summaries;
            CREATE POLICY p_v_ai_chat_summaries_owner ON files.v_ai_chat_summaries
                FOR ALL
                USING (
                    tenant_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))
                    AND tenant_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), ''))
                    AND owner_subject = ('org_user:' || (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')))
                )
                WITH CHECK (
                    tenant_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), ''))
                    AND tenant_id = (SELECT NULLIF(current_setting('vaulter.tenant_id', true), ''))
                    AND owner_subject = ('org_user:' || (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')))
                );

            DROP POLICY IF EXISTS p_v_ai_chat_messages_owner ON files.v_ai_chat_messages;
            CREATE POLICY p_v_ai_chat_messages_owner ON files.v_ai_chat_messages
                FOR ALL
                USING (
                    EXISTS (
                        SELECT 1 FROM files.v_ai_chat_sessions s
                        WHERE s.session_id = v_ai_chat_messages.session_id
                    )
                )
                WITH CHECK (
                    EXISTS (
                        SELECT 1 FROM files.v_ai_chat_sessions s
                        WHERE s.session_id = v_ai_chat_messages.session_id
                    )
                );

            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'office_files_runtime') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON
                        files.v_ai_chat_sessions,
                        files.v_ai_chat_messages,
                        files.v_ai_chat_rules,
                        files.v_ai_chat_summaries
                    TO office_files_runtime;
                END IF;
            END $$;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Additive chat tables are retained safely across rolling rollback.
    }
};
