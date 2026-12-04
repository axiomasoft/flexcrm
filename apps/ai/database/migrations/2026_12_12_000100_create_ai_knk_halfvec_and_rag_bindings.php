<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E10.4 KnowKit `ai_knk` halfvec(1024) schema + `ai.ai_rag_source_bindings.subject_contact_ids` GIN
 * + `ai.ai_pii_erasure_journal` (152-FZ / RKN Order #179) with 4-command InitPlan RLS (`S07`/`S08`/`S12`).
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
        return 'ai_knk';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai_knk, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            CREATE SCHEMA IF NOT EXISTS ai_knk AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai_knk FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai_knk TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;

            -- 1. KnowKit RAG documents (`ai_knk.knk_documents`)
            CREATE TABLE IF NOT EXISTS ai_knk.knk_documents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                knowkit_source_id char(26) COLLATE "C" NOT NULL,
                coarse_partition_key varchar(64) NOT NULL DEFAULT 'default',
                title text NOT NULL,
                status text NOT NULL DEFAULT 'indexed' CHECK (status IN ('pending', 'indexed', 'tombstoned')),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, knowkit_source_id)
            );
            CREATE INDEX IF NOT EXISTS idx_knk_documents_company_partition
                ON ai_knk.knk_documents (company_id, coarse_partition_key, status);

            -- 2. KnowKit RAG chunks strictly typed as `ext.halfvec(1024)` (half-precision 1024-dim embeddings)
            CREATE TABLE IF NOT EXISTS ai_knk.knk_chunks (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                document_id uuid NOT NULL REFERENCES ai_knk.knk_documents(id) ON DELETE CASCADE,
                coarse_partition_key varchar(64) NOT NULL DEFAULT 'default',
                chunk_index integer NOT NULL CHECK (chunk_index >= 0),
                content_text text COMPRESSION lz4 NOT NULL,
                embedding ext.halfvec(1024) NOT NULL,
                UNIQUE (document_id, chunk_index)
            );
            CREATE INDEX IF NOT EXISTS idx_knk_chunks_company_partition
                ON ai_knk.knk_chunks (company_id, coarse_partition_key, document_id);

            -- 3. Ensure `ai.ai_rag_source_bindings` carries GIN `subject_contact_ids` + `coarse_partition_key`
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
            CREATE INDEX IF NOT EXISTS ai_rag_subject_contacts_gin
                ON ai.ai_rag_source_bindings USING gin (subject_contact_ids);

            -- 4. 152-FZ / RKN Order #179 WORM erasure journal
            CREATE TABLE IF NOT EXISTS ai.ai_pii_erasure_journal (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                subject_identifier_ref varchar(255) NOT NULL,
                destroyed_categories text[] NOT NULL,
                is_system_name varchar(128) NOT NULL DEFAULT 'FlexCRM AI/RAG Subsystem',
                destruction_reason varchar(255) NOT NULL,
                destroyed_rows_count integer NOT NULL CHECK (destroyed_rows_count >= 0),
                destroyed_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                retain_until timestamptz NOT NULL DEFAULT (pg_catalog.clock_timestamp() + interval '3 years'),
                commission_act_ref varchar(128)
            );
            CREATE INDEX IF NOT EXISTS ai_pii_erasure_journal_company_idx
                ON ai.ai_pii_erasure_journal (company_id, destroyed_at DESC);
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
            SQL;

        foreach (['knk_documents' => 'knk_docs', 'knk_chunks' => 'knk_chunks'] as $tableName => $prefix) {
            foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
                $db->unprepared(sprintf(
                    'DROP POLICY IF EXISTS "%s_%s" ON "ai_knk"."%s";',
                    $prefix,
                    $suffix,
                    $tableName,
                ));
            }

            $rls->forTable($tableName, $prefix)
                ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
                ->withMaintenanceRole('ai_gateway_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete(true)
                ->withCustomPredicates(
                    select: $scope,
                    insert: $scope,
                    updateUsing: $scope,
                    updateCheck: $scope,
                    delete: $scope,
                )
                ->applyToTable();

            $db->unprepared(sprintf(
                'GRANT SELECT ON TABLE "ai_knk"."%s" TO flexcrm_archiver, flexcrm_replicator;',
                $tableName,
            ));
        }

        $aiRls = new RlsPolicyBuilder($db, 'ai');
        foreach (['select', 'insert', 'update', 'delete', 'maint'] as $suffix) {
            $db->unprepared(sprintf(
                'DROP POLICY IF EXISTS "ai_pii_erasure_%s" ON "ai"."ai_pii_erasure_journal";',
                $suffix,
            ));
        }
        $aiRls->forTable('ai_pii_erasure_journal', 'ai_pii_erasure')
            ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
            ->withMaintenanceRole('ai_gateway_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->appendOnlyWorm()
            ->withCustomPredicates(
                select: $scope,
                insert: $scope,
                updateUsing: $scope,
                updateCheck: $scope,
                delete: $scope,
            )
            ->applyToTable();

        $db->unprepared('GRANT SELECT ON TABLE ai.ai_pii_erasure_journal TO flexcrm_archiver, flexcrm_replicator;');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = pg_catalog, ai_knk, ai, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            DROP INDEX IF EXISTS ai.ai_rag_subject_contacts_gin;
            DROP TABLE IF EXISTS ai_knk.knk_chunks;
            DROP TABLE IF EXISTS ai_knk.knk_documents;
            SQL);
    }
};
