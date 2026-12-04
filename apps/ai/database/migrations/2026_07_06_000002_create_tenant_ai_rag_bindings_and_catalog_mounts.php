<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * Canonical single DDL source for tenant AI RAG bindings and federated catalog mounts (`CF-21`, `S08`, `S09`).
 * Consolidates `ai.ai_catalog_mounts` (superseding the duplicate `2026_12_01_000001_create_ai_catalog_mounts.php`)
 * with `max_disclosure_mode IN ('citation', 'snippet', 'reference_only')`, `readOnlyForRuntime()`,
 * 4-command InitPlan RLS + `ai_gateway_maintenance`, and non-zero advisory lock seed `7102`.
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
            CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            CREATE TABLE IF NOT EXISTS ai.ai_rag_source_bindings (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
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
                subject_contact_ids uuid[] NOT NULL DEFAULT '{}',
                coarse_partition_key varchar(64) NOT NULL DEFAULT 'default',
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
            ALTER TABLE ai.ai_rag_source_bindings ADD COLUMN IF NOT EXISTS subject_contact_ids uuid[] NOT NULL DEFAULT '{}';
            ALTER TABLE ai.ai_rag_source_bindings ADD COLUMN IF NOT EXISTS coarse_partition_key varchar(64) NOT NULL DEFAULT 'default';
            CREATE INDEX IF NOT EXISTS ai_rag_folder ON ai.ai_rag_source_bindings USING gist (folder_ltree ext.gist_ltree_ops);
            CREATE INDEX IF NOT EXISTS ai_rag_org ON ai.ai_rag_source_bindings USING gist (org_scope_ltree ext.gist_ltree_ops);
            CREATE INDEX IF NOT EXISTS ai_rag_acl ON ai.ai_rag_source_bindings USING gin (acl_principals);
            CREATE INDEX IF NOT EXISTS ai_rag_subject_contacts_gin ON ai.ai_rag_source_bindings USING gin (subject_contact_ids);
            CREATE INDEX IF NOT EXISTS ai_rag_source ON ai.ai_rag_source_bindings (company_id, source_system, source_entity_id);

            CREATE TABLE IF NOT EXISTS ai.ai_catalog_mounts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid,
                company_id uuid NOT NULL,
                catalog_code varchar(64) NOT NULL,
                remote_catalog_tenant_ulid char(26) COLLATE "C" NOT NULL,
                remote_catalog_kb_ulid char(26) COLLATE "C" NOT NULL,
                pinned_snapshot_ulid char(26) COLLATE "C" NOT NULL,
                manifest_digest char(64) COLLATE "C" NOT NULL CHECK (manifest_digest ~ '^[0-9a-f]{64}$'),
                tariff_feature_key varchar(64) NOT NULL CHECK (tariff_feature_key <> ''),
                required_app_seat varchar(64),
                max_disclosure_mode text NOT NULL CHECK (max_disclosure_mode IN ('citation', 'snippet', 'reference_only')),
                state text NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'revoked')),
                mounted_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                revoked_at timestamptz,
                CHECK ((state = 'revoked') = (revoked_at IS NOT NULL)),
                UNIQUE (company_id, catalog_code)
            );
            ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS account_id uuid;
            ALTER TABLE ai.ai_catalog_mounts ADD COLUMN IF NOT EXISTS required_app_seat varchar(64);
            CREATE INDEX IF NOT EXISTS idx_ai_catalog_mounts_company ON ai.ai_catalog_mounts (company_id, state, catalog_code);

            CREATE TABLE IF NOT EXISTS ai.ai_rag_erasure_requests (
                company_id uuid NOT NULL,
                id uuid NOT NULL,
                request_digest char(64) NOT NULL CHECK (request_digest ~ '^[0-9a-f]{64}$'),
                replay_key varchar(128) COLLATE "C" NOT NULL,
                subject_erasure_hmac bytea NOT NULL CHECK (octet_length(subject_erasure_hmac) = 32),
                source_refs jsonb NOT NULL CHECK (jsonb_typeof(source_refs) = 'array'),
                accepted_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, replay_key)
            );

            CREATE TABLE IF NOT EXISTS ai.ai_rag_ingest_intents (
                company_id uuid NOT NULL,
                event_id uuid NOT NULL,
                event_type text NOT NULL,
                source_entity_id uuid NOT NULL,
                event_payload jsonb NOT NULL CHECK (jsonb_typeof(event_payload) = 'object'),
                accepted_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                PRIMARY KEY (company_id, event_id)
            );
            CREATE INDEX IF NOT EXISTS ai_rag_ingest_source_events ON ai.ai_rag_ingest_intents (company_id, source_entity_id, event_type);

            CREATE OR REPLACE FUNCTION ai.rag_fence_source_binding() RETURNS trigger LANGUAGE plpgsql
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
                    IF NOT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(
                        'ai.rag.source:' || NEW.company_id::text || ':' || NEW.source_entity_id::text, 7102)) THEN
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
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_trigger
                    WHERE tgname = 'rag_fence_source_binding'
                      AND tgrelid = 'ai.ai_rag_source_bindings'::regclass
                ) THEN
                    CREATE TRIGGER rag_fence_source_binding BEFORE INSERT OR UPDATE ON ai.ai_rag_source_bindings
                        FOR EACH ROW EXECUTE FUNCTION ai.rag_fence_source_binding();
                END IF;
            END
            $$;
            REVOKE ALL ON FUNCTION ai.rag_fence_source_binding() FROM PUBLIC;
            SQL);

        foreach (['ai_rag_source_bindings', 'ai_catalog_mounts', 'ai_rag_erasure_requests', 'ai_rag_ingest_intents'] as $tableName) {
            foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
                $db->unprepared(sprintf(
                    'DROP POLICY IF EXISTS "%s_%s" ON "ai"."%s";',
                    $tableName,
                    $suffix,
                    $tableName,
                ));
            }
        }

        $predicate = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            SQL;

        $rls->forTable('ai_rag_source_bindings')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $predicate,
                insert: $predicate,
                updateUsing: $predicate,
                updateCheck: $predicate,
                delete: $predicate,
            )
            ->applyToTable();

        $catalogMountsPredicate = <<<'SQL'
            EXISTS (
                SELECT 1
                FROM public.tenant_binding tb
                WHERE tb.binding_id = 1
                  AND tb.account_id IS NOT NULL
                  AND tb.account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
            )
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            SQL;

        $rls->forTable('ai_catalog_mounts')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->readOnlyForRuntime(['ai_gateway_worker'], allowDelete: false)
            ->withCustomPredicates(
                select: $catalogMountsPredicate,
                insert: $catalogMountsPredicate,
                updateUsing: $catalogMountsPredicate,
                updateCheck: $catalogMountsPredicate,
                delete: $catalogMountsPredicate,
            )
            ->applyToTable();

        $rls->forTable('ai_rag_erasure_requests')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $predicate,
                insert: $predicate,
                updateUsing: $predicate,
                updateCheck: $predicate,
                delete: $predicate,
            )
            ->applyToTable();

        $rls->forTable('ai_rag_ingest_intents')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->readOnlyForRuntime(['ai_gateway_worker'], allowDelete: false)
            ->withCustomPredicates(
                select: $predicate,
                insert: $predicate,
                updateUsing: $predicate,
                updateCheck: $predicate,
                delete: $predicate,
            )
            ->applyToTable();

        $db->unprepared(<<<'SQL'
            REVOKE INSERT, UPDATE, DELETE ON TABLE ai.ai_catalog_mounts FROM ai_gateway_runtime;
            REVOKE INSERT, UPDATE, DELETE ON TABLE ai.ai_rag_ingest_intents FROM ai_gateway_runtime;
            GRANT SELECT ON TABLE
                ai.ai_rag_source_bindings,
                ai.ai_catalog_mounts,
                ai.ai_rag_erasure_requests,
                ai.ai_rag_ingest_intents
                TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS
                ai.ai_rag_ingest_intents,
                ai.ai_rag_erasure_requests,
                ai.ai_catalog_mounts,
                ai.ai_rag_source_bindings;
            DROP FUNCTION IF EXISTS ai.rag_fence_source_binding();
            SQL);
    }
};
