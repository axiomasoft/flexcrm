<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.4 — Tenant Data Plane SchemaSet `integration-aifina` (`integration.aifina_entity_links`,
 * `integration.aifina_sync_intents`, `integration.aifina_export_cursors`,
 * `integration.aifina_reconciliation_runs`) owned by `feed` (`feed_owner`) with PostgreSQL 19
 * `ENABLE + FORCE ROW LEVEL SECURITY`, 4 per-command InitPlan policies per table scoped
 * `TO feed_owner, feed_maintenance`, zero direct runtime/worker table grants, and pinned
 * `SECURITY DEFINER` (`SET search_path = pg_catalog, integration, pg_temp`) `v1` API routines.
 */
return new class extends FlexTenantMigration
{
    public const string SCHEMA_SET_NAME = 'integration-aifina';

    public function cell(): string
    {
        return 'feed';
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
        return 'feed_owner';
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
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_entity_links_ins ON integration.aifina_entity_links
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_entity_links_upd ON integration.aifina_entity_links
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_entity_links_del ON integration.aifina_entity_links
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            ALTER TABLE integration.aifina_sync_intents ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_sync_intents FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_sync_intents_sel ON integration.aifina_sync_intents
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_sync_intents_ins ON integration.aifina_sync_intents
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_sync_intents_upd ON integration.aifina_sync_intents
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_sync_intents_del ON integration.aifina_sync_intents
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            ALTER TABLE integration.aifina_export_cursors ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_export_cursors FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_export_cursors_sel ON integration.aifina_export_cursors
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_export_cursors_ins ON integration.aifina_export_cursors
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_export_cursors_upd ON integration.aifina_export_cursors
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_export_cursors_del ON integration.aifina_export_cursors
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            ALTER TABLE integration.aifina_reconciliation_runs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_reconciliation_runs FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_reconciliation_runs_sel ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_reconciliation_runs_ins ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_reconciliation_runs_upd ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_reconciliation_runs_del ON integration.aifina_reconciliation_runs
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE OR REPLACE FUNCTION integration.aifina_upsert_entity_link_v1(
                p_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_external_entity_type text,
                p_external_entity_id uuid,
                p_external_doc_number text,
                p_external_doc_date date,
                p_external_status text,
                p_local_entity_ref text,
                p_link_role text,
                p_accounting_account_code text,
                p_total_net_minor bigint,
                p_total_vat_minor bigint,
                p_total_gross_minor bigint,
                p_currency text,
                p_last_operation_id uuid,
                p_last_synced_at timestamptz
            ) RETURNS TABLE (link_id uuid)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_link_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_upsert_entity_link_v1'
                        USING ERRCODE = '42501';
                END IF;

                INSERT INTO integration.aifina_entity_links (
                    id,
                    account_id,
                    company_id,
                    external_entity_type,
                    external_entity_id,
                    external_doc_number,
                    external_doc_date,
                    external_status,
                    local_entity_ref,
                    link_role,
                    accounting_account_code,
                    total_net_minor,
                    total_vat_minor,
                    total_gross_minor,
                    currency,
                    last_operation_id,
                    last_synced_at
                ) VALUES (
                    p_id,
                    p_account_id,
                    p_company_id,
                    p_external_entity_type,
                    p_external_entity_id,
                    p_external_doc_number,
                    p_external_doc_date,
                    p_external_status,
                    p_local_entity_ref,
                    p_link_role,
                    p_accounting_account_code,
                    p_total_net_minor,
                    p_total_vat_minor,
                    p_total_gross_minor,
                    p_currency,
                    p_last_operation_id,
                    p_last_synced_at
                )
                ON CONFLICT (account_id, company_id, external_entity_type, external_entity_id, local_entity_ref, link_role)
                DO UPDATE SET
                    external_doc_number = EXCLUDED.external_doc_number,
                    external_doc_date = EXCLUDED.external_doc_date,
                    external_status = EXCLUDED.external_status,
                    accounting_account_code = EXCLUDED.accounting_account_code,
                    total_net_minor = EXCLUDED.total_net_minor,
                    total_vat_minor = EXCLUDED.total_vat_minor,
                    total_gross_minor = EXCLUDED.total_gross_minor,
                    currency = EXCLUDED.currency,
                    last_operation_id = EXCLUDED.last_operation_id,
                    last_synced_at = EXCLUDED.last_synced_at
                RETURNING integration.aifina_entity_links.id INTO v_link_id;

                RETURN QUERY SELECT v_link_id;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_find_entity_links_by_local_ref_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_local_entity_ref text
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                external_entity_type text,
                external_entity_id uuid,
                external_doc_number text,
                external_doc_date date,
                external_status text,
                local_entity_ref text,
                link_role text,
                accounting_account_code text,
                total_net_minor bigint,
                total_vat_minor bigint,
                total_gross_minor bigint,
                currency char(3),
                last_operation_id uuid,
                last_synced_at timestamptz
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_find_entity_links_by_local_ref_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    l.id,
                    l.account_id,
                    l.company_id,
                    l.external_entity_type,
                    l.external_entity_id,
                    l.external_doc_number,
                    l.external_doc_date,
                    l.external_status,
                    l.local_entity_ref,
                    l.link_role,
                    l.accounting_account_code,
                    l.total_net_minor,
                    l.total_vat_minor,
                    l.total_gross_minor,
                    l.currency,
                    l.last_operation_id,
                    l.last_synced_at
                FROM integration.aifina_entity_links AS l
                WHERE l.account_id = p_account_id
                  AND l.company_id = p_company_id
                  AND l.local_entity_ref = p_local_entity_ref
                ORDER BY l.external_doc_date DESC, l.id ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_find_entity_links_by_ext_refs_v1(
                p_account_id uuid,
                p_company_ids jsonb,
                p_external_entity_refs jsonb
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                external_entity_type text,
                external_entity_id uuid,
                external_doc_number text,
                external_doc_date date,
                external_status text,
                local_entity_ref text,
                link_role text,
                accounting_account_code text,
                total_net_minor bigint,
                total_vat_minor bigint,
                total_gross_minor bigint,
                currency char(3),
                last_operation_id uuid,
                last_synced_at timestamptz
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_find_entity_links_by_ext_refs_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    l.id,
                    l.account_id,
                    l.company_id,
                    l.external_entity_type,
                    l.external_entity_id,
                    l.external_doc_number,
                    l.external_doc_date,
                    l.external_status,
                    l.local_entity_ref,
                    l.link_role,
                    l.accounting_account_code,
                    l.total_net_minor,
                    l.total_vat_minor,
                    l.total_gross_minor,
                    l.currency,
                    l.last_operation_id,
                    l.last_synced_at
                FROM integration.aifina_entity_links AS l
                WHERE l.account_id = p_account_id
                  AND l.company_id = ANY(ARRAY(SELECT pg_catalog.jsonb_array_elements_text(p_company_ids)::uuid))
                  AND l.external_entity_ref = ANY(ARRAY(SELECT pg_catalog.jsonb_array_elements_text(p_external_entity_refs)))
                ORDER BY l.last_synced_at DESC, l.id ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_record_sync_intent_v1(
                p_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_operation_id uuid,
                p_idempotency_key text,
                p_source_event_type text,
                p_source_entity_ref text,
                p_document_revision integer,
                p_accounting_account_code text,
                p_total_net_minor bigint,
                p_total_vat_minor bigint,
                p_total_gross_minor bigint,
                p_payload_jcs jsonb,
                p_payload_jcs_sha256 text,
                p_now timestamptz
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                operation_id uuid,
                idempotency_key char(64),
                source_event_type text,
                source_entity_ref text,
                document_revision integer,
                accounting_account_code text,
                total_net_minor bigint,
                total_vat_minor bigint,
                total_gross_minor bigint,
                payload_jcs_sha256 char(64),
                delivery_state text,
                fence_token bigint,
                aifina_journal_entry_id uuid,
                cursor_seq bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_record_sync_intent_v1'
                        USING ERRCODE = '42501';
                END IF;

                INSERT INTO integration.aifina_sync_intents (
                    id,
                    account_id,
                    company_id,
                    operation_id,
                    idempotency_key,
                    source_event_type,
                    source_entity_ref,
                    document_revision,
                    accounting_account_code,
                    total_net_minor,
                    total_vat_minor,
                    total_gross_minor,
                    payload_jcs,
                    payload_jcs_sha256,
                    delivery_state,
                    fence_token,
                    attempt_count,
                    created_at,
                    updated_at
                ) VALUES (
                    p_id,
                    p_account_id,
                    p_company_id,
                    p_operation_id,
                    p_idempotency_key,
                    p_source_event_type,
                    p_source_entity_ref,
                    p_document_revision,
                    p_accounting_account_code,
                    p_total_net_minor,
                    p_total_vat_minor,
                    p_total_gross_minor,
                    p_payload_jcs,
                    p_payload_jcs_sha256,
                    'pending',
                    0,
                    0,
                    p_now,
                    p_now
                )
                ON CONFLICT (account_id, company_id, idempotency_key) DO NOTHING;

                RETURN QUERY
                SELECT
                    s.id,
                    s.account_id,
                    s.company_id,
                    s.operation_id,
                    s.idempotency_key,
                    s.source_event_type,
                    s.source_entity_ref,
                    s.document_revision,
                    s.accounting_account_code,
                    s.total_net_minor,
                    s.total_vat_minor,
                    s.total_gross_minor,
                    s.payload_jcs_sha256,
                    s.delivery_state,
                    s.fence_token,
                    s.aifina_journal_entry_id,
                    s.cursor_seq
                FROM integration.aifina_sync_intents AS s
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.idempotency_key = p_idempotency_key;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_claim_sync_intents_v1(
                p_account_id uuid,
                p_now timestamptz,
                p_lease_until timestamptz,
                p_limit integer
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                operation_id uuid,
                idempotency_key char(64),
                source_event_type text,
                source_entity_ref text,
                document_revision integer,
                accounting_account_code text,
                total_net_minor bigint,
                total_vat_minor bigint,
                total_gross_minor bigint,
                payload_jcs jsonb,
                payload_jcs_sha256 char(64),
                prior_delivery_state text,
                delivery_state text,
                fence_token bigint,
                attempt_count integer,
                cursor_seq bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_claim_sync_intents_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                WITH candidate AS (
                    SELECT
                        s.id,
                        s.delivery_state AS prior_state
                    FROM integration.aifina_sync_intents AS s
                    WHERE s.account_id = p_account_id
                      AND (
                          s.delivery_state = 'pending'
                          OR (s.delivery_state IN ('in_flight', 'uncertain') AND (s.locked_until IS NULL OR s.locked_until <= p_now))
                      )
                    ORDER BY s.cursor_seq ASC
                    LIMIT GREATEST(1, LEAST(100, p_limit))
                    FOR UPDATE SKIP LOCKED
                ),
                claimed AS (
                    UPDATE integration.aifina_sync_intents AS u
                    SET delivery_state = CASE WHEN c.prior_state = 'uncertain' THEN 'uncertain' ELSE 'in_flight' END,
                        fence_token = u.fence_token + 1,
                        locked_until = p_lease_until,
                        attempt_count = u.attempt_count + 1,
                        updated_at = p_now
                    FROM candidate AS c
                    WHERE u.id = c.id
                    RETURNING
                        u.id,
                        u.account_id,
                        u.company_id,
                        u.operation_id,
                        u.idempotency_key,
                        u.source_event_type,
                        u.source_entity_ref,
                        u.document_revision,
                        u.accounting_account_code,
                        u.total_net_minor,
                        u.total_vat_minor,
                        u.total_gross_minor,
                        u.payload_jcs,
                        u.payload_jcs_sha256,
                        c.prior_state,
                        u.delivery_state,
                        u.fence_token,
                        u.attempt_count,
                        u.cursor_seq
                )
                SELECT * FROM claimed ORDER BY claimed.cursor_seq ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_apply_fenced_outcome_v1(
                p_intent_id uuid,
                p_expected_fence_token bigint,
                p_next_delivery_state text,
                p_journal_entry_id uuid,
                p_error_code text,
                p_now timestamptz
            ) RETURNS TABLE (affected_rows integer)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_rows integer := 0;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL THEN
                    RAISE EXCEPTION 'S08 missing tenant context on integration.aifina_apply_fenced_outcome_v1'
                        USING ERRCODE = '42501';
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                SET delivery_state = p_next_delivery_state,
                    aifina_journal_entry_id = COALESCE(p_journal_entry_id, s.aifina_journal_entry_id),
                    last_error_code = p_error_code,
                    locked_until = NULL,
                    updated_at = p_now
                WHERE s.id = p_intent_id
                  AND s.account_id = v_ctx_account_id
                  AND s.fence_token = p_expected_fence_token
                  AND s.delivery_state <> 'posted_confirmed';

                GET DIAGNOSTICS v_rows = ROW_COUNT;
                RETURN QUERY SELECT v_rows;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_get_export_cursor_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_stream_code text,
                p_for_update boolean
            ) RETURNS TABLE (
                acked_cursor_seq bigint,
                last_ack_operation_id uuid,
                last_ack_receipt_sha256 char(64)
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_get_export_cursor_v1'
                        USING ERRCODE = '42501';
                END IF;

                IF p_for_update THEN
                    RETURN QUERY
                    SELECT
                        c.acked_cursor_seq,
                        c.last_ack_operation_id,
                        c.last_ack_receipt_sha256
                    FROM integration.aifina_export_cursors AS c
                    WHERE c.account_id = p_account_id
                      AND c.company_id = p_company_id
                      AND c.stream_code = p_stream_code
                    FOR UPDATE NOWAIT;
                ELSE
                    RETURN QUERY
                    SELECT
                        c.acked_cursor_seq,
                        c.last_ack_operation_id,
                        c.last_ack_receipt_sha256
                    FROM integration.aifina_export_cursors AS c
                    WHERE c.account_id = p_account_id
                      AND c.company_id = p_company_id
                      AND c.stream_code = p_stream_code;
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_pull_account62_batch_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_after_cursor_seq bigint,
                p_limit integer
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                operation_id uuid,
                idempotency_key char(64),
                source_event_type text,
                source_entity_ref text,
                document_revision integer,
                accounting_account_code text,
                total_net_minor bigint,
                total_vat_minor bigint,
                total_gross_minor bigint,
                payload_jcs jsonb,
                payload_jcs_sha256 char(64),
                delivery_state text,
                aifina_journal_entry_id uuid,
                cursor_seq bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_pull_account62_batch_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    s.id,
                    s.account_id,
                    s.company_id,
                    s.operation_id,
                    s.idempotency_key,
                    s.source_event_type,
                    s.source_entity_ref,
                    s.document_revision,
                    s.accounting_account_code,
                    s.total_net_minor,
                    s.total_vat_minor,
                    s.total_gross_minor,
                    s.payload_jcs,
                    s.payload_jcs_sha256,
                    s.delivery_state,
                    s.aifina_journal_entry_id,
                    s.cursor_seq
                FROM integration.aifina_sync_intents AS s
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.accounting_account_code LIKE '62%'
                  AND s.cursor_seq > p_after_cursor_seq
                ORDER BY s.cursor_seq ASC
                LIMIT GREATEST(1, LEAST(500, p_limit));
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_list_account62_cursor_window_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_after_cursor_seq bigint,
                p_up_to_cursor_seq bigint
            ) RETURNS TABLE (
                cursor_seq bigint,
                operation_id uuid,
                idempotency_key char(64),
                document_revision integer,
                accounting_account_code text,
                total_gross_minor bigint,
                payload_jcs_sha256 char(64)
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_list_account62_cursor_window_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    s.cursor_seq,
                    s.operation_id,
                    s.idempotency_key,
                    s.document_revision,
                    s.accounting_account_code,
                    s.total_gross_minor,
                    s.payload_jcs_sha256
                FROM integration.aifina_sync_intents AS s
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.accounting_account_code LIKE '62%'
                  AND s.cursor_seq > p_after_cursor_seq
                  AND s.cursor_seq <= p_up_to_cursor_seq
                ORDER BY s.cursor_seq ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_commit_account62_cursor_ack_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_stream_code text,
                p_after_cursor_seq bigint,
                p_up_to_cursor_seq bigint,
                p_new_acked_seq bigint,
                p_ack_operation_id uuid,
                p_receipt_sha256 text,
                p_now timestamptz
            ) RETURNS TABLE (transitioned_count integer)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_transitioned integer := 0;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_commit_account62_cursor_ack_v1'
                        USING ERRCODE = '42501';
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                SET delivery_state = 'delivered_awaiting_posting',
                    fence_token = s.fence_token + 1,
                    locked_until = NULL,
                    updated_at = p_now
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.accounting_account_code LIKE '62%'
                  AND s.cursor_seq > p_after_cursor_seq
                  AND s.cursor_seq <= p_up_to_cursor_seq
                  AND s.delivery_state IN ('pending', 'in_flight');

                GET DIAGNOSTICS v_transitioned = ROW_COUNT;

                INSERT INTO integration.aifina_export_cursors (
                    account_id,
                    company_id,
                    stream_code,
                    acked_cursor_seq,
                    last_ack_operation_id,
                    last_ack_receipt_sha256,
                    acked_at,
                    updated_at
                ) VALUES (
                    p_account_id,
                    p_company_id,
                    p_stream_code,
                    p_new_acked_seq,
                    p_ack_operation_id,
                    p_receipt_sha256,
                    p_now,
                    p_now
                )
                ON CONFLICT (account_id, company_id, stream_code)
                DO UPDATE SET
                    acked_cursor_seq = GREATEST(integration.aifina_export_cursors.acked_cursor_seq, EXCLUDED.acked_cursor_seq),
                    last_ack_operation_id = EXCLUDED.last_ack_operation_id,
                    last_ack_receipt_sha256 = EXCLUDED.last_ack_receipt_sha256,
                    acked_at = EXCLUDED.acked_at,
                    updated_at = EXCLUDED.updated_at;

                RETURN QUERY SELECT v_transitioned;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_confirm_sync_intent_posting_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_operation_id uuid,
                p_journal_entry_id uuid,
                p_now timestamptz
            ) RETURNS TABLE (
                updated_count integer,
                source_entity_ref text
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_updated integer := 0;
                v_source_ref text := '';
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_confirm_sync_intent_posting_v1'
                        USING ERRCODE = '42501';
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                SET delivery_state = 'posted_confirmed',
                    fence_token = s.fence_token + 1,
                    aifina_journal_entry_id = p_journal_entry_id,
                    locked_until = NULL,
                    last_error_code = NULL,
                    updated_at = p_now
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.operation_id = p_operation_id
                RETURNING s.source_entity_ref INTO v_source_ref;

                GET DIAGNOSTICS v_updated = ROW_COUNT;
                RETURN QUERY SELECT v_updated, COALESCE(v_source_ref, '');
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_flag_sync_intent_discrepancy_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_operation_id uuid,
                p_reason_code text,
                p_now timestamptz
            ) RETURNS TABLE (updated_count integer)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_updated integer := 0;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_flag_sync_intent_discrepancy_v1'
                        USING ERRCODE = '42501';
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                SET delivery_state = 'discrepancy_flagged',
                    fence_token = s.fence_token + 1,
                    locked_until = NULL,
                    last_error_code = p_reason_code,
                    updated_at = p_now
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.operation_id = p_operation_id;

                GET DIAGNOSTICS v_updated = ROW_COUNT;
                RETURN QUERY SELECT v_updated;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_list_period_sync_intents_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_accounting_account_code text,
                p_period_start date,
                p_period_end date
            ) RETURNS TABLE (
                operation_id uuid,
                total_net_minor bigint,
                total_vat_minor bigint,
                total_gross_minor bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_list_period_sync_intents_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    s.operation_id,
                    s.total_net_minor,
                    s.total_vat_minor,
                    s.total_gross_minor
                FROM integration.aifina_sync_intents AS s
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.accounting_account_code = p_accounting_account_code
                  AND s.delivery_state IN ('delivered_awaiting_posting', 'posted_confirmed', 'discrepancy_flagged')
                  AND s.created_at >= (p_period_start)::timestamptz
                  AND s.created_at < (p_period_end + 1)::timestamptz
                ORDER BY s.cursor_seq ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_record_reconciliation_run_v1(
                p_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_period_start date,
                p_period_end date,
                p_accounting_account_code text,
                p_crm_operation_count integer,
                p_aifina_operation_count integer,
                p_crm_net_minor bigint,
                p_aifina_net_minor bigint,
                p_crm_vat_minor bigint,
                p_aifina_vat_minor bigint,
                p_crm_gross_minor bigint,
                p_aifina_gross_minor bigint,
                p_status text,
                p_missing_operation_ids uuid[],
                p_discrepancy_task_id uuid,
                p_executed_at timestamptz
            ) RETURNS TABLE (run_id uuid)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_record_reconciliation_run_v1'
                        USING ERRCODE = '42501';
                END IF;

                INSERT INTO integration.aifina_reconciliation_runs (
                    id,
                    account_id,
                    company_id,
                    period_start,
                    period_end,
                    accounting_account_code,
                    crm_operation_count,
                    aifina_operation_count,
                    crm_net_minor,
                    aifina_net_minor,
                    crm_vat_minor,
                    aifina_vat_minor,
                    crm_gross_minor,
                    aifina_gross_minor,
                    status,
                    missing_operation_ids,
                    discrepancy_task_id,
                    executed_at
                ) VALUES (
                    p_id,
                    p_account_id,
                    p_company_id,
                    p_period_start,
                    p_period_end,
                    p_accounting_account_code,
                    p_crm_operation_count,
                    p_aifina_operation_count,
                    p_crm_net_minor,
                    p_aifina_net_minor,
                    p_crm_vat_minor,
                    p_aifina_vat_minor,
                    p_crm_gross_minor,
                    p_aifina_gross_minor,
                    p_status,
                    p_missing_operation_ids,
                    p_discrepancy_task_id,
                    p_executed_at
                );

                RETURN QUERY SELECT p_id;
            END;
            $$;

            REVOKE ALL ON SCHEMA integration FROM PUBLIC;
            REVOKE ALL ON
                integration.aifina_entity_links,
                integration.aifina_sync_intents,
                integration.aifina_export_cursors,
                integration.aifina_reconciliation_runs
            FROM PUBLIC;
            GRANT USAGE ON SCHEMA integration TO crm_core_runtime, crm_core_worker;

            REVOKE ALL ON FUNCTION
                integration.aifina_upsert_entity_link_v1(uuid, uuid, uuid, text, uuid, text, date, text, text, text, text, bigint, bigint, bigint, text, uuid, timestamptz),
                integration.aifina_find_entity_links_by_local_ref_v1(uuid, uuid, text),
                integration.aifina_find_entity_links_by_ext_refs_v1(uuid, jsonb, jsonb),
                integration.aifina_record_sync_intent_v1(uuid, uuid, uuid, uuid, text, text, text, integer, text, bigint, bigint, bigint, jsonb, text, timestamptz),
                integration.aifina_claim_sync_intents_v1(uuid, timestamptz, timestamptz, integer),
                integration.aifina_apply_fenced_outcome_v1(uuid, bigint, text, uuid, text, timestamptz),
                integration.aifina_get_export_cursor_v1(uuid, uuid, text, boolean),
                integration.aifina_pull_account62_batch_v1(uuid, uuid, bigint, integer),
                integration.aifina_list_account62_cursor_window_v1(uuid, uuid, bigint, bigint),
                integration.aifina_commit_account62_cursor_ack_v1(uuid, uuid, text, bigint, bigint, bigint, uuid, text, timestamptz),
                integration.aifina_confirm_sync_intent_posting_v1(uuid, uuid, uuid, uuid, timestamptz),
                integration.aifina_flag_sync_intent_discrepancy_v1(uuid, uuid, uuid, text, timestamptz),
                integration.aifina_list_period_sync_intents_v1(uuid, uuid, text, date, date),
                integration.aifina_record_reconciliation_run_v1(uuid, uuid, uuid, date, date, text, integer, integer, bigint, bigint, bigint, bigint, bigint, bigint, text, uuid[], uuid, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_upsert_entity_link_v1(uuid, uuid, uuid, text, uuid, text, date, text, text, text, text, bigint, bigint, bigint, text, uuid, timestamptz),
                integration.aifina_find_entity_links_by_local_ref_v1(uuid, uuid, text),
                integration.aifina_find_entity_links_by_ext_refs_v1(uuid, jsonb, jsonb),
                integration.aifina_record_sync_intent_v1(uuid, uuid, uuid, uuid, text, text, text, integer, text, bigint, bigint, bigint, jsonb, text, timestamptz),
                integration.aifina_claim_sync_intents_v1(uuid, timestamptz, timestamptz, integer),
                integration.aifina_apply_fenced_outcome_v1(uuid, bigint, text, uuid, text, timestamptz),
                integration.aifina_get_export_cursor_v1(uuid, uuid, text, boolean),
                integration.aifina_pull_account62_batch_v1(uuid, uuid, bigint, integer),
                integration.aifina_list_account62_cursor_window_v1(uuid, uuid, bigint, bigint),
                integration.aifina_commit_account62_cursor_ack_v1(uuid, uuid, text, bigint, bigint, bigint, uuid, text, timestamptz),
                integration.aifina_confirm_sync_intent_posting_v1(uuid, uuid, uuid, uuid, timestamptz),
                integration.aifina_flag_sync_intent_discrepancy_v1(uuid, uuid, uuid, text, timestamptz),
                integration.aifina_list_period_sync_intents_v1(uuid, uuid, text, date, date),
                integration.aifina_record_reconciliation_run_v1(uuid, uuid, uuid, date, date, text, integer, integer, bigint, bigint, bigint, bigint, bigint, bigint, text, uuid[], uuid, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_record_reconciliation_run_v1(uuid, uuid, uuid, date, date, text, integer, integer, bigint, bigint, bigint, bigint, bigint, bigint, text, uuid[], uuid, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_list_period_sync_intents_v1(uuid, uuid, text, date, date);
            DROP FUNCTION IF EXISTS integration.aifina_flag_sync_intent_discrepancy_v1(uuid, uuid, uuid, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_confirm_sync_intent_posting_v1(uuid, uuid, uuid, uuid, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_commit_account62_cursor_ack_v1(uuid, uuid, text, bigint, bigint, bigint, uuid, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_list_account62_cursor_window_v1(uuid, uuid, bigint, bigint);
            DROP FUNCTION IF EXISTS integration.aifina_pull_account62_batch_v1(uuid, uuid, bigint, integer);
            DROP FUNCTION IF EXISTS integration.aifina_get_export_cursor_v1(uuid, uuid, text, boolean);
            DROP FUNCTION IF EXISTS integration.aifina_apply_fenced_outcome_v1(uuid, bigint, text, uuid, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_claim_sync_intents_v1(uuid, timestamptz, timestamptz, integer);
            DROP FUNCTION IF EXISTS integration.aifina_record_sync_intent_v1(uuid, uuid, uuid, uuid, text, text, text, integer, text, bigint, bigint, bigint, jsonb, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_find_entity_links_by_ext_refs_v1(uuid, jsonb, jsonb);
            DROP FUNCTION IF EXISTS integration.aifina_find_entity_links_by_local_ref_v1(uuid, uuid, text);
            DROP FUNCTION IF EXISTS integration.aifina_upsert_entity_link_v1(uuid, uuid, uuid, text, uuid, text, date, text, text, text, text, bigint, bigint, bigint, text, uuid, timestamptz);
            DROP TABLE IF EXISTS integration.aifina_reconciliation_runs;
            DROP TABLE IF EXISTS integration.aifina_export_cursors;
            DROP TABLE IF EXISTS integration.aifina_sync_intents;
            DROP TABLE IF EXISTS integration.aifina_entity_links;
            SQL);
    }
};
