<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Database\TenantAiSchemaMigration;

return new class extends TenantAiSchemaMigration
{
    public function up(): void
    {
        $db = $this->enter('ai');
        $db->unprepared(<<<'SQL'
            CREATE TABLE ai.ai_rag_source_bindings (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL,
                knowkit_source_id char(26) COLLATE "C" NOT NULL,
                knowkit_revision_id char(26) COLLATE "C" NOT NULL,
                source_system text NOT NULL CHECK (source_system IN ('vaulter','crm','chatom','soc','tsk')),
                source_entity_type text NOT NULL,
                source_entity_id uuid NOT NULL,
                drive_id uuid,
                folder_ltree ext.ltree,
                org_scope_ltree ext.ltree,
                visibility_scope text NOT NULL,
                owner_actor_id uuid,
                acl_principals text[] NOT NULL DEFAULT '{}',
                acl_epoch bigint NOT NULL DEFAULT 0 CHECK (acl_epoch >= 0),
                taint_level text NOT NULL CHECK (taint_level IN ('T_SYSTEM','U_INTERNAL_CONTENT','U_EXTERNAL_UNTRUSTED')),
                taint_flags jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(taint_flags) = 'array'),
                is_tombstoned boolean NOT NULL DEFAULT false,
                tombstoned_at timestamptz,
                source_event_seq bigint NOT NULL DEFAULT 0 CHECK (source_event_seq >= 0),
                CHECK (is_tombstoned = (tombstoned_at IS NOT NULL)),
                CHECK (knowkit_source_id ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
                CHECK (knowkit_revision_id ~ '^[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
                UNIQUE (company_id, knowkit_revision_id)
            ) WITH (autovacuum_parallel_workers=4);
            CREATE INDEX ai_rag_folder ON ai.ai_rag_source_bindings USING gist (folder_ltree ext.gist_ltree_ops);
            CREATE INDEX ai_rag_org ON ai.ai_rag_source_bindings USING gist (org_scope_ltree ext.gist_ltree_ops);
            CREATE INDEX ai_rag_acl ON ai.ai_rag_source_bindings USING gin (acl_principals);
            CREATE INDEX ai_rag_source ON ai.ai_rag_source_bindings (company_id, source_system, source_entity_id);

            CREATE TABLE ai.ai_catalog_mounts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL,
                catalog_code varchar(64) NOT NULL,
                remote_catalog_tenant_ulid char(26) COLLATE "C" NOT NULL,
                remote_catalog_kb_ulid char(26) COLLATE "C" NOT NULL,
                pinned_snapshot_ulid char(26) COLLATE "C" NOT NULL,
                manifest_digest char(64) COLLATE "C" NOT NULL CHECK (manifest_digest ~ '^[0-9a-f]{64}$'),
                tariff_feature_key varchar(64) NOT NULL CHECK (tariff_feature_key <> ''),
                max_disclosure_mode text NOT NULL CHECK (max_disclosure_mode IN ('snippet', 'reference_only')),
                state text NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'revoked')),
                mounted_at timestamptz NOT NULL DEFAULT now(),
                revoked_at timestamptz,
                CHECK ((state = 'revoked') = (revoked_at IS NOT NULL)),
                UNIQUE (company_id, catalog_code)
            );
            CREATE TABLE ai.ai_rag_erasure_requests (
                company_id uuid NOT NULL,
                id uuid NOT NULL,
                request_digest char(64) NOT NULL CHECK (request_digest ~ '^[0-9a-f]{64}$'),
                replay_key varchar(128) COLLATE "C" NOT NULL,
                subject_erasure_hmac bytea NOT NULL CHECK (octet_length(subject_erasure_hmac) = 32),
                source_refs jsonb NOT NULL CHECK (jsonb_typeof(source_refs) = 'array'),
                accepted_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, replay_key)
            );
            CREATE TABLE ai.ai_rag_ingest_intents (
                company_id uuid NOT NULL,
                event_id uuid NOT NULL,
                event_type text NOT NULL,
                source_entity_id uuid NOT NULL,
                event_payload jsonb NOT NULL CHECK (jsonb_typeof(event_payload) = 'object'),
                accepted_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (company_id, event_id)
            );
            CREATE INDEX ai_rag_ingest_source_events ON ai.ai_rag_ingest_intents (company_id, source_entity_id, event_type);

            CREATE FUNCTION ai.rag_fence_source_binding() RETURNS trigger LANGUAGE plpgsql
                SET search_path = pg_catalog, pg_temp AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (OLD.company_id, OLD.knowkit_revision_id, OLD.knowkit_source_id, OLD.source_system, OLD.source_entity_type, OLD.source_entity_id)
                        IS DISTINCT FROM (NEW.company_id, NEW.knowkit_revision_id, NEW.knowkit_source_id, NEW.source_system, NEW.source_entity_type, NEW.source_entity_id)
                        OR OLD.acl_epoch > NEW.acl_epoch OR OLD.source_event_seq > NEW.source_event_seq
                        OR (OLD.is_tombstoned AND NOT NEW.is_tombstoned) THEN
                        RAISE EXCEPTION 'RAG source identity or fence cannot be changed' USING ERRCODE = '23514';
                    END IF;
                END IF;
                IF TG_OP = 'INSERT' AND NEW.source_system = 'vaulter' THEN
                    IF NOT pg_try_advisory_xact_lock(hashtextextended(
                        'ai.rag.source:' || NEW.company_id::text || ':' || NEW.source_entity_id::text, 0)) THEN
                        RAISE EXCEPTION 'RAG source is busy' USING ERRCODE = '55P03';
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM ai.ai_rag_ingest_intents e
                        WHERE (e.company_id, e.source_entity_id) = (NEW.company_id, NEW.source_entity_id)
                            AND e.event_type = 'vaulter.node.purged'
                    ) THEN
                        RAISE EXCEPTION 'RAG source was purged' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER rag_fence_source_binding BEFORE INSERT OR UPDATE ON ai.ai_rag_source_bindings
                FOR EACH ROW EXECUTE FUNCTION ai.rag_fence_source_binding();
            REVOKE ALL ON FUNCTION ai.rag_fence_source_binding() FROM PUBLIC;
            SQL);
        $predicate = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
            SQL;
        foreach (['ai_rag_source_bindings', 'ai_catalog_mounts', 'ai_rag_erasure_requests', 'ai_rag_ingest_intents'] as $table) {
            $this->protect($db, 'ai.'.$table, $predicate, 'SELECT, INSERT, UPDATE');
        }
        $db->unprepared('REVOKE INSERT, UPDATE ON ai.ai_catalog_mounts FROM ai_gateway_runtime;
            REVOKE INSERT, UPDATE ON ai.ai_rag_ingest_intents FROM ai_gateway_runtime; RESET ROLE');
    }

    public function down(): void
    {
        $db = $this->enter('ai', rollback: true);
        $db->unprepared('DROP TABLE ai.ai_rag_ingest_intents, ai.ai_rag_erasure_requests,
            ai.ai_catalog_mounts, ai.ai_rag_source_bindings; DROP FUNCTION ai.rag_fence_source_binding(); RESET ROLE');
    }
};
