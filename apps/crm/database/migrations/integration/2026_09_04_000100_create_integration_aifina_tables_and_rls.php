<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.4 — Tenant Data Plane SchemaSet `integration-aifina` (`integration.aifina_entity_links`,
 * `integration.aifina_sync_intents`, `integration.aifina_export_cursors`,
 * `integration.aifina_reconciliation_runs`) with PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY`,
 * 4 per-command InitPlan policies per table, 0 cross-schema foreign keys, and 0 float columns.
 */
return new class extends FlexTenantMigration
{
    public const string SCHEMA_SET_NAME = 'integration-aifina';

    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    public function schemaSetName(): string
    {
        return self::SCHEMA_SET_NAME;
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'integration';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS integration;

            CREATE TABLE IF NOT EXISTS integration.aifina_entity_links (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                external_entity_type    text COLLATE "C" NOT NULL
                    CHECK (external_entity_type IN (
                        'aifina.invoice',
                        'aifina.act_reconciliation',
                        'aifina.posting_journal'
                    )),
                external_entity_id      uuid NOT NULL,
                external_entity_ref     text COLLATE "C" GENERATED ALWAYS AS (external_entity_type || ':' || external_entity_id::text) STORED,
                external_doc_number     text COLLATE "C" NOT NULL,
                external_doc_date       date NOT NULL,
                external_status         text COLLATE "C" NOT NULL
                    CHECK (external_status IN (
                        'draft',
                        'posted',
                        'partially_paid',
                        'paid',
                        'discrepancy',
                        'voided'
                    )),
                local_entity_ref        text COLLATE "C" NOT NULL,
                link_role               text COLLATE "C" NOT NULL
                    CHECK (link_role IN (
                        'primary_source',
                        'counterparty',
                        'posting_result',
                        'reconciliation_subject'
                    )),
                accounting_account_code text COLLATE "C",
                total_net_minor         bigint NOT NULL DEFAULT 0,
                total_vat_minor         bigint NOT NULL DEFAULT 0,
                total_gross_minor       bigint NOT NULL DEFAULT 0
                    CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                currency                char(3) NOT NULL DEFAULT 'RUB',
                last_operation_id       uuid NOT NULL,
                last_synced_at          timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, external_entity_type, external_entity_id, local_entity_ref, link_role)
            );

            CREATE INDEX IF NOT EXISTS idx_aifina_links_local_ref
                ON integration.aifina_entity_links (account_id, company_id, local_entity_ref)
                INCLUDE (external_entity_type, external_entity_id, external_doc_number, external_status, total_gross_minor);

            CREATE INDEX IF NOT EXISTS idx_aifina_links_ext_ref
                ON integration.aifina_entity_links (account_id, company_id, external_entity_type, external_entity_id);

            CREATE TABLE IF NOT EXISTS integration.aifina_sync_intents (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                operation_id            uuid NOT NULL UNIQUE,
                idempotency_key         char(64) NOT NULL,
                source_event_type       text COLLATE "C" NOT NULL
                    CHECK (source_event_type IN (
                        'core.finance.document_ready.v1',
                        'billing.subledger.journal_ready.v1',
                        'legacy.account62.export.v1'
                    )),
                source_entity_ref       text COLLATE "C" NOT NULL,
                document_revision       integer NOT NULL DEFAULT 1
                    CHECK (document_revision >= 1),
                accounting_account_code text COLLATE "C" NOT NULL,
                total_net_minor         bigint NOT NULL,
                total_vat_minor         bigint NOT NULL,
                total_gross_minor       bigint NOT NULL
                    CHECK (total_gross_minor = total_net_minor + total_vat_minor),
                payload_jcs             jsonb NOT NULL,
                payload_jcs_sha256      char(64) NOT NULL,
                delivery_state          text COLLATE "C" NOT NULL DEFAULT 'pending'
                    CHECK (delivery_state IN (
                        'pending',
                        'in_flight',
                        'uncertain',
                        'delivered_awaiting_posting',
                        'posted_confirmed',
                        'discrepancy_flagged',
                        'dead_letter'
                    )),
                fence_token             bigint NOT NULL DEFAULT 0,
                locked_until            timestamptz,
                attempt_count           integer NOT NULL DEFAULT 0,
                aifina_journal_entry_id uuid,
                cursor_seq              bigint GENERATED ALWAYS AS IDENTITY,
                last_error_code         text COLLATE "C",
                created_at              timestamptz NOT NULL DEFAULT now(),
                updated_at              timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, idempotency_key)
            );

            CREATE INDEX IF NOT EXISTS idx_aifina_intents_dispatch
                ON integration.aifina_sync_intents (account_id, delivery_state, locked_until, cursor_seq);

            CREATE INDEX IF NOT EXISTS idx_aifina_intents_account62_cursor
                ON integration.aifina_sync_intents (account_id, company_id, cursor_seq)
                WHERE accounting_account_code LIKE '62%';

            CREATE TABLE IF NOT EXISTS integration.aifina_export_cursors (
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                stream_code             text COLLATE "C" NOT NULL DEFAULT 'account_62_receivables',
                acked_cursor_seq        bigint NOT NULL DEFAULT 0
                    CHECK (acked_cursor_seq >= 0),
                last_ack_operation_id   uuid,
                last_ack_receipt_sha256 char(64),
                acked_at                timestamptz,
                updated_at              timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (account_id, company_id, stream_code)
            );

            CREATE TABLE IF NOT EXISTS integration.aifina_reconciliation_runs (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                company_id              uuid NOT NULL,
                period_start            date NOT NULL,
                period_end              date NOT NULL,
                accounting_account_code text COLLATE "C" NOT NULL,
                crm_operation_count     integer NOT NULL,
                aifina_operation_count  integer NOT NULL,
                crm_net_minor           bigint NOT NULL,
                aifina_net_minor        bigint NOT NULL,
                crm_vat_minor           bigint NOT NULL,
                aifina_vat_minor        bigint NOT NULL,
                crm_gross_minor         bigint NOT NULL,
                aifina_gross_minor      bigint NOT NULL,
                diff_gross_minor        bigint GENERATED ALWAYS AS (crm_gross_minor - aifina_gross_minor) STORED,
                status                  text COLLATE "C" NOT NULL
                    CHECK (status IN ('matched_zero_drift', 'discrepancy_detected', 'resolved')),
                missing_operation_ids   uuid[] NOT NULL DEFAULT ARRAY[]::uuid[],
                discrepancy_task_id     uuid,
                executed_at             timestamptz NOT NULL DEFAULT now()
            );

            ALTER TABLE integration.aifina_entity_links ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_entity_links FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_entity_links_sel ON integration.aifina_entity_links
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_entity_links_ins ON integration.aifina_entity_links
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_entity_links_upd ON integration.aifina_entity_links
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_entity_links_del ON integration.aifina_entity_links
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            ALTER TABLE integration.aifina_sync_intents ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_sync_intents FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_sync_intents_sel ON integration.aifina_sync_intents
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_sync_intents_ins ON integration.aifina_sync_intents
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_sync_intents_upd ON integration.aifina_sync_intents
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_sync_intents_del ON integration.aifina_sync_intents
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            ALTER TABLE integration.aifina_export_cursors ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_export_cursors FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_export_cursors_sel ON integration.aifina_export_cursors
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_export_cursors_ins ON integration.aifina_export_cursors
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_export_cursors_upd ON integration.aifina_export_cursors
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_export_cursors_del ON integration.aifina_export_cursors
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            ALTER TABLE integration.aifina_reconciliation_runs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_reconciliation_runs FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_reconciliation_runs_sel ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_reconciliation_runs_ins ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_reconciliation_runs_upd ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_aifina_reconciliation_runs_del ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            REVOKE ALL ON SCHEMA integration FROM PUBLIC;
            REVOKE ALL ON
                integration.aifina_entity_links,
                integration.aifina_sync_intents,
                integration.aifina_export_cursors,
                integration.aifina_reconciliation_runs
            FROM PUBLIC;
            GRANT USAGE ON SCHEMA integration TO crm_core_runtime, crm_core_worker, flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON
                integration.aifina_entity_links,
                integration.aifina_sync_intents,
                integration.aifina_export_cursors,
                integration.aifina_reconciliation_runs
            TO crm_core_runtime, crm_core_worker;
            GRANT SELECT ON
                integration.aifina_entity_links,
                integration.aifina_sync_intents,
                integration.aifina_export_cursors,
                integration.aifina_reconciliation_runs
            TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS integration.aifina_reconciliation_runs;
            DROP TABLE IF EXISTS integration.aifina_export_cursors;
            DROP TABLE IF EXISTS integration.aifina_sync_intents;
            DROP TABLE IF EXISTS integration.aifina_entity_links;
            SQL);
    }
};
