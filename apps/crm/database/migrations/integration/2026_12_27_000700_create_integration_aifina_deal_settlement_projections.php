<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C62a — Additive expand migration creating isolated deal settlement projection tables and
 * pinned `SECURITY DEFINER` routines strictly separated from `integration.aifina_entity_links`
 * and legacy `integration.aifina_export_cursors` (`account_62_receivables`).
 *
 * Guarantees (`S01`, `S07`, `S08`, `S09`, `Z301`, `Z303`):
 * - Dedicated stream `deal_settlement_projection_v1` per C61a/b/c (`aifina@ece8a7f4`).
 * - Stores only the permitted minimum of status and integer minor-unit sums (zero tokens).
 * - Atomic staging build (`staging` -> verified `published` swap) alongside any active copy.
 * - Atomic page + cursor + event ledger commit under non-blocking `FOR UPDATE NOWAIT`.
 * - Idempotent replay by `(event_id, body_digest)`; conflicting body or currency stops cursor.
 * - Broken predecessor link stops cursor movement and prevents publishing fresh totals.
 * - `TOMBSTONE_ACCESS_REVOKED` deletes hidden row and clears `complete` (withdraws deal total).
 * - PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` with 4 InitPlan policies per table
 *   scoped `TO feed_owner, feed_maintenance`, zero direct runtime table grants.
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

            CREATE TABLE IF NOT EXISTS integration.aifina_settlement_projection_builds (
                build_id                    uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                  uuid NOT NULL,
                company_id                  uuid NOT NULL,
                stream_code                 text COLLATE "C" NOT NULL
                    CHECK (stream_code = 'deal_settlement_projection_v1'),
                tenant_id                   text COLLATE "C" NOT NULL
                    CHECK (tenant_id ~ '^[a-z]{2,6}_[0-9A-HJKMNP-TV-Z]{26}$'),
                org_id                      text COLLATE "C" NOT NULL
                    CHECK (org_id ~ '^org_[0-9A-HJKMNP-TV-Z]{26}$'),
                external_system             text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(external_system)) BETWEEN 1 AND 64),
                role_scope                  text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(role_scope)) BETWEEN 2 AND 64),
                direction_scope             text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(direction_scope)) BETWEEN 1 AND 512),
                subscription_id             text COLLATE "C" NOT NULL
                    CHECK (subscription_id ~ '^sub_[0-9A-HJKMNP-TV-Z]{26}$'),
                subscription_version        integer NOT NULL
                    CHECK (subscription_version >= 1),
                policy_epoch                integer NOT NULL
                    CHECK (policy_epoch >= 1),
                permission_version          integer NOT NULL
                    CHECK (permission_version >= 1),
                mapping_version             integer NOT NULL
                    CHECK (mapping_version >= 1),
                assignment_epoch            integer NOT NULL
                    CHECK (assignment_epoch >= 1),
                source_origin_lineage_id    text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(source_origin_lineage_id)) BETWEEN 4 AND 128),
                source_lineage_id           text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(source_lineage_id)) BETWEEN 4 AND 128),
                source_db_writer_epoch      integer NOT NULL
                    CHECK (source_db_writer_epoch >= 1),
                consumer_restore_generation integer NOT NULL
                    CHECK (consumer_restore_generation >= 1),
                min_reader_version          text COLLATE "C" NOT NULL DEFAULT '1.0'
                    CHECK (min_reader_version ~ '^[1-9][0-9]*\.[0-9]+$'),
                reader_version              text COLLATE "C" NOT NULL DEFAULT '1.0'
                    CHECK (reader_version ~ '^[0-9]+\.[0-9]+$'),
                state                       text COLLATE "C" NOT NULL DEFAULT 'staging'
                    CHECK (state IN ('staging', 'published', 'withdrawn', 'failed')),
                snapshot_token              text COLLATE "C",
                watermark_commit_seq        bigint NOT NULL DEFAULT 0
                    CHECK (watermark_commit_seq >= 0),
                watermark_tie_breaker_id    text COLLATE "C" NOT NULL DEFAULT '',
                watermark_wal_lsn           text COLLATE "C" NOT NULL DEFAULT '0/0'
                    CHECK (watermark_wal_lsn ~ '^[0-9A-Fa-f]+/[0-9A-Fa-f]+$'),
                watermark_snapshot_tx_id    text COLLATE "C" NOT NULL DEFAULT '0:0:',
                last_event_id               text COLLATE "C",
                last_commit_seq             bigint NOT NULL DEFAULT 0
                    CHECK (last_commit_seq >= 0),
                last_cursor                 text COLLATE "C",
                settlement_version          text COLLATE "C"
                    CHECK (settlement_version IS NULL OR settlement_version ~ '^r[0-9]+$'),
                source_time_utc             timestamptz,
                complete                    boolean NOT NULL DEFAULT false,
                cursor_stopped              boolean NOT NULL DEFAULT false,
                last_problem_code           text COLLATE "C",
                withdrawn_reason            text COLLATE "C",
                parity_verified_at          timestamptz,
                published_at                timestamptz,
                created_at                  timestamptz NOT NULL DEFAULT now(),
                updated_at                  timestamptz NOT NULL DEFAULT now()
            );

            CREATE UNIQUE INDEX IF NOT EXISTS uq_aifina_proj_builds_active_published
                ON integration.aifina_settlement_projection_builds (
                    account_id,
                    company_id,
                    org_id,
                    external_system,
                    role_scope,
                    direction_scope
                )
                WHERE state = 'published';

            CREATE INDEX IF NOT EXISTS idx_aifina_proj_builds_subscription
                ON integration.aifina_settlement_projection_builds (
                    account_id,
                    company_id,
                    subscription_id,
                    state,
                    updated_at DESC
                );

            CREATE TABLE IF NOT EXISTS integration.aifina_settlement_projection_rows (
                id                  uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                build_id            uuid NOT NULL
                    REFERENCES integration.aifina_settlement_projection_builds (build_id) ON DELETE CASCADE,
                account_id          uuid NOT NULL,
                company_id          uuid NOT NULL,
                org_id              text COLLATE "C" NOT NULL
                    CHECK (org_id ~ '^org_[0-9A-HJKMNP-TV-Z]{26}$'),
                external_system     text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(external_system)) BETWEEN 1 AND 64),
                row_key             text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(row_key)) BETWEEN 8 AND 256),
                deal_uuid           uuid NOT NULL,
                invoice_id          text COLLATE "C" NOT NULL
                    CHECK (invoice_id ~ '^[a-z]{2,6}_[0-9A-HJKMNP-TV-Z]{26}$'),
                currency            char(3) COLLATE "C" NOT NULL
                    CHECK (currency ~ '^[A-Z]{3}$'),
                document_status     text COLLATE "C" NOT NULL
                    CHECK (document_status IN ('DRAFT', 'POSTED', 'CANCELLED')),
                settlement_state    text COLLATE "C" NOT NULL
                    CHECK (settlement_state IN (
                        'UNPAID',
                        'PARTIAL',
                        'PAID',
                        'RECONCILIATION_REQUIRED',
                        'NO_OPEN_ITEM',
                        'PENDING_CONFIRMATION',
                        'DISPUTED'
                    )),
                document_revision   text COLLATE "C" NOT NULL
                    CHECK (document_revision ~ '^[1-9][0-9]*$'),
                settlement_version  text COLLATE "C" NOT NULL
                    CHECK (settlement_version ~ '^r[0-9]+$'),
                total_gross_minor   bigint NOT NULL,
                paid_minor          bigint NOT NULL,
                due_minor           bigint NOT NULL,
                open_item_present   boolean NOT NULL,
                history_available   boolean NOT NULL,
                discrepancy_code    text COLLATE "C",
                source_time_utc     timestamptz NOT NULL,
                policy_epoch        integer NOT NULL CHECK (policy_epoch >= 1),
                permission_version  integer NOT NULL CHECK (permission_version >= 1),
                assignment_epoch    integer NOT NULL CHECK (assignment_epoch >= 1),
                updated_at          timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, build_id, row_key),
                UNIQUE (account_id, company_id, build_id, deal_uuid, invoice_id)
            );

            CREATE INDEX IF NOT EXISTS idx_aifina_proj_rows_deal
                ON integration.aifina_settlement_projection_rows (account_id, company_id, build_id, deal_uuid, currency);

            CREATE TABLE IF NOT EXISTS integration.aifina_settlement_projection_events (
                id                  uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                build_id            uuid NOT NULL
                    REFERENCES integration.aifina_settlement_projection_builds (build_id) ON DELETE CASCADE,
                account_id          uuid NOT NULL,
                company_id          uuid NOT NULL,
                event_id            text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(event_id)) BETWEEN 8 AND 128),
                prev_event_id       text COLLATE "C",
                commit_seq          bigint NOT NULL CHECK (commit_seq >= 1),
                op_kind             text COLLATE "C" NOT NULL
                    CHECK (op_kind IN ('UPSERT', 'DELETE', 'TOMBSTONE_ACCESS_REVOKED', 'RESET_REQUIRED')),
                row_key             text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(row_key)) BETWEEN 8 AND 256),
                deal_uuid           uuid NOT NULL,
                invoice_id          text COLLATE "C" NOT NULL
                    CHECK (invoice_id ~ '^[a-z]{2,6}_[0-9A-HJKMNP-TV-Z]{26}$'),
                currency            char(3) COLLATE "C" NOT NULL
                    CHECK (currency ~ '^[A-Z]{3}$'),
                settlement_version  text COLLATE "C" NOT NULL
                    CHECK (settlement_version ~ '^r[0-9]+$'),
                body_digest         text COLLATE "C" NOT NULL
                    CHECK (body_digest ~ '^sha256:[0-9a-f]{64}$'),
                applied_at          timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, build_id, event_id)
            );

            CREATE INDEX IF NOT EXISTS idx_aifina_proj_events_build_seq
                ON integration.aifina_settlement_projection_events (account_id, company_id, build_id, commit_seq ASC);

            ALTER TABLE integration.aifina_settlement_projection_builds ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_settlement_projection_builds FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_proj_builds_sel ON integration.aifina_settlement_projection_builds
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_builds_ins ON integration.aifina_settlement_projection_builds
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_proj_builds_upd ON integration.aifina_settlement_projection_builds
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_builds_del ON integration.aifina_settlement_projection_builds
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            ALTER TABLE integration.aifina_settlement_projection_rows ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_settlement_projection_rows FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_proj_rows_sel ON integration.aifina_settlement_projection_rows
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_rows_ins ON integration.aifina_settlement_projection_rows
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_proj_rows_upd ON integration.aifina_settlement_projection_rows
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_rows_del ON integration.aifina_settlement_projection_rows
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            ALTER TABLE integration.aifina_settlement_projection_events ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_settlement_projection_events FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_proj_events_sel ON integration.aifina_settlement_projection_events
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_events_ins ON integration.aifina_settlement_projection_events
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_proj_events_upd ON integration.aifina_settlement_projection_events
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_events_del ON integration.aifina_settlement_projection_events
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE OR REPLACE FUNCTION integration.aifina_projection_begin_build_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_stream_code text,
                p_tenant_id text,
                p_org_id text,
                p_external_system text,
                p_role_scope text,
                p_direction_scope text,
                p_subscription_id text,
                p_subscription_version integer,
                p_policy_epoch integer,
                p_permission_version integer,
                p_mapping_version integer,
                p_assignment_epoch integer,
                p_source_origin_lineage_id text,
                p_source_lineage_id text,
                p_source_db_writer_epoch integer,
                p_consumer_restore_generation integer,
                p_reader_version text,
                p_now timestamptz
            ) RETURNS TABLE (build_id uuid, state text)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_begin_build_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_begin_build_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF p_stream_code IS DISTINCT FROM 'deal_settlement_projection_v1' THEN
                    RAISE EXCEPTION 'aifina.subscription.legacy_stream_rejected: expected deal_settlement_projection_v1'
                        USING ERRCODE = 'P0001';
                END IF;

                INSERT INTO integration.aifina_settlement_projection_builds (
                    build_id,
                    account_id,
                    company_id,
                    stream_code,
                    tenant_id,
                    org_id,
                    external_system,
                    role_scope,
                    direction_scope,
                    subscription_id,
                    subscription_version,
                    policy_epoch,
                    permission_version,
                    mapping_version,
                    assignment_epoch,
                    source_origin_lineage_id,
                    source_lineage_id,
                    source_db_writer_epoch,
                    consumer_restore_generation,
                    min_reader_version,
                    reader_version,
                    state,
                    complete,
                    cursor_stopped,
                    created_at,
                    updated_at
                ) VALUES (
                    p_build_id,
                    p_account_id,
                    p_company_id,
                    p_stream_code,
                    p_tenant_id,
                    p_org_id,
                    p_external_system,
                    p_role_scope,
                    p_direction_scope,
                    p_subscription_id,
                    p_subscription_version,
                    p_policy_epoch,
                    p_permission_version,
                    p_mapping_version,
                    p_assignment_epoch,
                    p_source_origin_lineage_id,
                    p_source_lineage_id,
                    p_source_db_writer_epoch,
                    p_consumer_restore_generation,
                    '1.0',
                    p_reader_version,
                    'staging',
                    false,
                    false,
                    p_now,
                    p_now
                );

                RETURN QUERY SELECT p_build_id, 'staging'::text;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_apply_snapshot_page_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_snapshot_token text,
                p_watermark_commit_seq bigint,
                p_watermark_tie_breaker_id text,
                p_watermark_wal_lsn text,
                p_watermark_snapshot_tx_id text,
                p_settlement_version text,
                p_source_time_utc timestamptz,
                p_complete boolean,
                p_next_page_cursor text,
                p_rows jsonb,
                p_now timestamptz
            ) RETURNS TABLE (
                applied_rows integer,
                complete boolean,
                last_cursor text
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_build integration.aifina_settlement_projection_builds%ROWTYPE;
                v_row jsonb;
                v_applied integer := 0;
                v_existing_currency char(3);
                v_row_currency char(3);
                v_deal_uuid uuid;
                v_invoice_id text;
                v_row_key text;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_apply_snapshot_page_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_apply_snapshot_page_v1'
                        USING ERRCODE = '42501';
                END IF;

                SELECT * INTO v_build
                FROM integration.aifina_settlement_projection_builds AS b
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id
                FOR UPDATE NOWAIT;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: projection build not found'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.state NOT IN ('staging') THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: snapshot page requires staging build'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build cursor is stopped'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.last_cursor IS NOT NULL AND p_next_page_cursor IS NOT NULL AND v_build.last_cursor = p_next_page_cursor THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: repeated nextPageCursor'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.snapshot_token IS NOT NULL AND v_build.snapshot_token IS DISTINCT FROM p_snapshot_token THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: snapshotToken changed mid-build'
                        USING ERRCODE = 'P0001';
                END IF;

                FOR v_row IN SELECT * FROM pg_catalog.jsonb_array_elements(COALESCE(p_rows, '[]'::jsonb))
                LOOP
                    v_deal_uuid := (v_row->>'dealUuid')::uuid;
                    v_invoice_id := v_row->>'invoiceId';
                    v_row_currency := (v_row->>'currency')::char(3);
                    v_row_key := v_row->>'rowKey';

                    SELECT r.currency INTO v_existing_currency
                    FROM integration.aifina_settlement_projection_rows AS r
                    WHERE r.account_id = p_account_id
                      AND r.company_id = p_company_id
                      AND r.build_id = p_build_id
                      AND r.deal_uuid = v_deal_uuid
                      AND r.invoice_id = v_invoice_id;

                    IF FOUND AND v_existing_currency IS DISTINCT FROM v_row_currency THEN
                        RAISE EXCEPTION 'aifina.subscription.body_conflict: currency mismatch for invoice %', v_invoice_id
                            USING ERRCODE = 'P0001';
                    END IF;

                    INSERT INTO integration.aifina_settlement_projection_rows (
                        build_id,
                        account_id,
                        company_id,
                        org_id,
                        external_system,
                        row_key,
                        deal_uuid,
                        invoice_id,
                        currency,
                        document_status,
                        settlement_state,
                        document_revision,
                        settlement_version,
                        total_gross_minor,
                        paid_minor,
                        due_minor,
                        open_item_present,
                        history_available,
                        discrepancy_code,
                        source_time_utc,
                        policy_epoch,
                        permission_version,
                        assignment_epoch,
                        updated_at
                    ) VALUES (
                        p_build_id,
                        p_account_id,
                        p_company_id,
                        v_build.org_id,
                        v_build.external_system,
                        v_row_key,
                        v_deal_uuid,
                        v_invoice_id,
                        v_row_currency,
                        v_row->>'documentStatus',
                        v_row->>'settlementState',
                        v_row->>'documentRevision',
                        v_row->>'settlementVersion',
                        (v_row->'totalGross'->>'minor')::bigint,
                        (v_row->'paid'->>'minor')::bigint,
                        (v_row->'due'->>'minor')::bigint,
                        (v_row->>'openItemPresent')::boolean,
                        (v_row->>'historyAvailable')::boolean,
                        NULLIF(v_row->>'discrepancyCode', ''),
                        p_source_time_utc,
                        v_build.policy_epoch,
                        v_build.permission_version,
                        v_build.assignment_epoch,
                        p_now
                    )
                    ON CONFLICT (account_id, company_id, build_id, row_key)
                    DO UPDATE SET
                        document_status = EXCLUDED.document_status,
                        settlement_state = EXCLUDED.settlement_state,
                        document_revision = EXCLUDED.document_revision,
                        settlement_version = EXCLUDED.settlement_version,
                        total_gross_minor = EXCLUDED.total_gross_minor,
                        paid_minor = EXCLUDED.paid_minor,
                        due_minor = EXCLUDED.due_minor,
                        open_item_present = EXCLUDED.open_item_present,
                        history_available = EXCLUDED.history_available,
                        discrepancy_code = EXCLUDED.discrepancy_code,
                        source_time_utc = EXCLUDED.source_time_utc,
                        updated_at = EXCLUDED.updated_at;

                    v_applied := v_applied + 1;
                END LOOP;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET snapshot_token = p_snapshot_token,
                    watermark_commit_seq = p_watermark_commit_seq,
                    watermark_tie_breaker_id = p_watermark_tie_breaker_id,
                    watermark_wal_lsn = p_watermark_wal_lsn,
                    watermark_snapshot_tx_id = p_watermark_snapshot_tx_id,
                    last_commit_seq = GREATEST(b.last_commit_seq, p_watermark_commit_seq),
                    settlement_version = p_settlement_version,
                    source_time_utc = p_source_time_utc,
                    complete = p_complete AND (p_next_page_cursor IS NULL),
                    last_cursor = p_next_page_cursor,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT v_applied, (p_complete AND (p_next_page_cursor IS NULL)), p_next_page_cursor;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_apply_change_page_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_from_commit_seq bigint,
                p_to_commit_seq bigint,
                p_to_tie_breaker_id text,
                p_to_wal_lsn text,
                p_to_snapshot_tx_id text,
                p_next_cursor text,
                p_page_complete boolean,
                p_events jsonb,
                p_now timestamptz
            ) RETURNS TABLE (
                applied_count integer,
                replayed_count integer,
                deleted_count integer,
                complete boolean,
                last_event_id text,
                last_cursor text
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_build integration.aifina_settlement_projection_builds%ROWTYPE;
                v_evt jsonb;
                v_existing_evt integration.aifina_settlement_projection_events%ROWTYPE;
                v_existing_currency char(3);
                v_event_id text;
                v_prev_event_id text;
                v_commit_seq bigint;
                v_op_kind text;
                v_row_key text;
                v_deal_uuid uuid;
                v_invoice_id text;
                v_currency char(3);
                v_settlement_version text;
                v_body_digest text;
                v_row jsonb;
                v_last_event_id text;
                v_last_settlement_version text;
                v_applied integer := 0;
                v_replayed integer := 0;
                v_deleted integer := 0;
                v_complete boolean;
                v_saw_tombstone boolean := false;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_apply_change_page_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_apply_change_page_v1'
                        USING ERRCODE = '42501';
                END IF;

                SELECT * INTO v_build
                FROM integration.aifina_settlement_projection_builds AS b
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id
                FOR UPDATE NOWAIT;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: projection build not found'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.state NOT IN ('staging', 'published') THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: build is not active for change application'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build cursor is stopped'
                        USING ERRCODE = 'P0001';
                END IF;
                IF p_from_commit_seq > v_build.last_commit_seq THEN
                    RAISE EXCEPTION 'aifina.subscription.gap_detected: fromWatermark commitSeq % exceeds build position %', p_from_commit_seq, v_build.last_commit_seq
                        USING ERRCODE = 'P0001';
                END IF;
                IF p_from_commit_seq < v_build.last_commit_seq AND jsonb_array_length(COALESCE(p_events, '[]'::jsonb)) = 0 THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: empty change page behind build position %', v_build.last_commit_seq
                        USING ERRCODE = 'P0001';
                END IF;

                v_last_event_id := v_build.last_event_id;
                v_last_settlement_version := v_build.settlement_version;
                v_complete := p_page_complete;

                FOR v_evt IN SELECT * FROM pg_catalog.jsonb_array_elements(COALESCE(p_events, '[]'::jsonb))
                LOOP
                    v_event_id := v_evt->>'eventId';
                    v_prev_event_id := NULLIF(v_evt->>'prevEventId', '');
                    v_commit_seq := (v_evt->>'commitSeq')::bigint;
                    v_op_kind := v_evt->>'opKind';
                    v_row_key := v_evt->>'rowKey';
                    v_deal_uuid := (v_evt->>'dealUuid')::uuid;
                    v_invoice_id := v_evt->>'invoiceId';
                    v_currency := (v_evt->>'currency')::char(3);
                    v_settlement_version := v_evt->>'settlementVersion';
                    v_body_digest := v_evt->>'bodyDigest';
                    v_row := v_evt->'row';

                    -- 1. Check idempotency / conflicting body by event_id
                    SELECT * INTO v_existing_evt
                    FROM integration.aifina_settlement_projection_events AS e
                    WHERE e.account_id = p_account_id
                      AND e.company_id = p_company_id
                      AND e.build_id = p_build_id
                      AND e.event_id = v_event_id;

                    IF FOUND THEN
                        IF v_existing_evt.body_digest = v_body_digest
                            AND v_existing_evt.op_kind = v_op_kind
                            AND v_existing_evt.row_key = v_row_key
                            AND v_existing_evt.currency = v_currency
                            AND v_existing_evt.settlement_version = v_settlement_version
                        THEN
                            v_replayed := v_replayed + 1;
                            CONTINUE;
                        END IF;
                        RAISE EXCEPTION 'aifina.subscription.body_conflict: event % redelivered with conflicting payload', v_event_id
                            USING ERRCODE = 'P0001';
                    END IF;

                    -- 2. Verify predecessor linkage (never rely on r11/r12/r13 label arithmetic!)
                    IF v_last_event_id IS NULL THEN
                        IF v_prev_event_id IS NOT NULL THEN
                            RAISE EXCEPTION 'aifina.subscription.gap_detected: expected initial null prevEventId before %', v_event_id
                                USING ERRCODE = 'P0001';
                        END IF;
                    ELSE
                        IF v_prev_event_id IS DISTINCT FROM v_last_event_id THEN
                            RAISE EXCEPTION 'aifina.subscription.gap_detected: expected prevEventId % before %', v_last_event_id, v_event_id
                                USING ERRCODE = 'P0001';
                        END IF;
                    END IF;

                    -- 3. Check currency consistency for (deal_uuid, invoice_id)
                    SELECT r.currency INTO v_existing_currency
                    FROM integration.aifina_settlement_projection_rows AS r
                    WHERE r.account_id = p_account_id
                      AND r.company_id = p_company_id
                      AND r.build_id = p_build_id
                      AND r.deal_uuid = v_deal_uuid
                      AND r.invoice_id = v_invoice_id;

                    IF FOUND AND v_existing_currency IS DISTINCT FROM v_currency THEN
                        RAISE EXCEPTION 'aifina.subscription.body_conflict: currency mismatch for invoice %', v_invoice_id
                            USING ERRCODE = 'P0001';
                    END IF;

                    -- 4. Apply operation
                    IF v_op_kind = 'RESET_REQUIRED' THEN
                        RAISE EXCEPTION 'aifina.subscription.stale_cursor: RESET_REQUIRED received for event %', v_event_id
                            USING ERRCODE = 'P0001';
                    ELSIF v_op_kind = 'UPSERT' THEN
                        IF v_row IS NULL OR jsonb_typeof(v_row) <> 'object' THEN
                            RAISE EXCEPTION 'aifina.subscription.body_conflict: UPSERT event % missing row object', v_event_id
                                USING ERRCODE = 'P0001';
                        END IF;

                        INSERT INTO integration.aifina_settlement_projection_rows (
                            build_id,
                            account_id,
                            company_id,
                            org_id,
                            external_system,
                            row_key,
                            deal_uuid,
                            invoice_id,
                            currency,
                            document_status,
                            settlement_state,
                            document_revision,
                            settlement_version,
                            total_gross_minor,
                            paid_minor,
                            due_minor,
                            open_item_present,
                            history_available,
                            discrepancy_code,
                            source_time_utc,
                            policy_epoch,
                            permission_version,
                            assignment_epoch,
                            updated_at
                        ) VALUES (
                            p_build_id,
                            p_account_id,
                            p_company_id,
                            v_build.org_id,
                            v_build.external_system,
                            v_row_key,
                            v_deal_uuid,
                            v_invoice_id,
                            v_currency,
                            v_row->>'documentStatus',
                            v_row->>'settlementState',
                            v_row->>'documentRevision',
                            v_row->>'settlementVersion',
                            (v_row->'totalGross'->>'minor')::bigint,
                            (v_row->'paid'->>'minor')::bigint,
                            (v_row->'due'->>'minor')::bigint,
                            (v_row->>'openItemPresent')::boolean,
                            (v_row->>'historyAvailable')::boolean,
                            NULLIF(v_row->>'discrepancyCode', ''),
                            COALESCE(v_build.source_time_utc, p_now),
                            v_build.policy_epoch,
                            v_build.permission_version,
                            v_build.assignment_epoch,
                            p_now
                        )
                        ON CONFLICT (account_id, company_id, build_id, row_key)
                        DO UPDATE SET
                            document_status = EXCLUDED.document_status,
                            settlement_state = EXCLUDED.settlement_state,
                            document_revision = EXCLUDED.document_revision,
                            settlement_version = EXCLUDED.settlement_version,
                            total_gross_minor = EXCLUDED.total_gross_minor,
                            paid_minor = EXCLUDED.paid_minor,
                            due_minor = EXCLUDED.due_minor,
                            open_item_present = EXCLUDED.open_item_present,
                            history_available = EXCLUDED.history_available,
                            discrepancy_code = EXCLUDED.discrepancy_code,
                            updated_at = EXCLUDED.updated_at;

                        v_applied := v_applied + 1;
                    ELSIF v_op_kind IN ('DELETE', 'TOMBSTONE_ACCESS_REVOKED') THEN
                        DELETE FROM integration.aifina_settlement_projection_rows AS r
                        WHERE r.account_id = p_account_id
                          AND r.company_id = p_company_id
                          AND r.build_id = p_build_id
                          AND r.row_key = v_row_key;

                        v_deleted := v_deleted + 1;
                        IF v_op_kind = 'TOMBSTONE_ACCESS_REVOKED' THEN
                            v_saw_tombstone := true;
                        END IF;
                    END IF;

                    INSERT INTO integration.aifina_settlement_projection_events (
                        build_id,
                        account_id,
                        company_id,
                        event_id,
                        prev_event_id,
                        commit_seq,
                        op_kind,
                        row_key,
                        deal_uuid,
                        invoice_id,
                        currency,
                        settlement_version,
                        body_digest,
                        applied_at
                    ) VALUES (
                        p_build_id,
                        p_account_id,
                        p_company_id,
                        v_event_id,
                        v_prev_event_id,
                        v_commit_seq,
                        v_op_kind,
                        v_row_key,
                        v_deal_uuid,
                        v_invoice_id,
                        v_currency,
                        v_settlement_version,
                        v_body_digest,
                        p_now
                    );

                    v_last_event_id := v_event_id;
                    v_last_settlement_version := v_settlement_version;
                END LOOP;

                IF v_saw_tombstone THEN
                    v_complete := false;
                END IF;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET watermark_commit_seq = GREATEST(b.watermark_commit_seq, p_to_commit_seq),
                    watermark_tie_breaker_id = p_to_tie_breaker_id,
                    watermark_wal_lsn = p_to_wal_lsn,
                    watermark_snapshot_tx_id = p_to_snapshot_tx_id,
                    last_commit_seq = GREATEST(b.last_commit_seq, p_to_commit_seq),
                    last_event_id = v_last_event_id,
                    last_cursor = COALESCE(p_next_cursor, b.last_cursor),
                    settlement_version = COALESCE(v_last_settlement_version, b.settlement_version),
                    complete = CASE
                        WHEN v_saw_tombstone THEN false
                        WHEN v_applied = 0 AND v_deleted = 0 AND v_replayed > 0 THEN b.complete
                        ELSE v_complete
                    END,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT
                    v_applied,
                    v_replayed,
                    v_deleted,
                    CASE
                        WHEN v_saw_tombstone THEN false
                        WHEN v_applied = 0 AND v_deleted = 0 AND v_replayed > 0 THEN v_build.complete
                        ELSE v_complete
                    END,
                    v_last_event_id,
                    COALESCE(p_next_cursor, v_build.last_cursor);
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_get_build_rows_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid
            ) RETURNS TABLE (
                row_key text,
                deal_uuid uuid,
                invoice_id text,
                currency text,
                document_status text,
                settlement_state text,
                document_revision text,
                settlement_version text,
                total_gross_minor bigint,
                paid_minor bigint,
                due_minor bigint,
                open_item_present boolean,
                history_available boolean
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
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_get_build_rows_v1'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    r.row_key,
                    r.deal_uuid,
                    r.invoice_id,
                    btrim(r.currency),
                    r.document_status,
                    r.settlement_state,
                    r.document_revision,
                    r.settlement_version,
                    r.total_gross_minor,
                    r.paid_minor,
                    r.due_minor,
                    r.open_item_present,
                    r.history_available
                FROM integration.aifina_settlement_projection_rows AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.build_id = p_build_id
                ORDER BY r.row_key ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_publish_build_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_now timestamptz
            ) RETURNS TABLE (build_id uuid, state text)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_build integration.aifina_settlement_projection_builds%ROWTYPE;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_publish_build_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_publish_build_v1'
                        USING ERRCODE = '42501';
                END IF;

                SELECT * INTO v_build
                FROM integration.aifina_settlement_projection_builds AS b
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id
                FOR UPDATE NOWAIT;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: projection build not found'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.state <> 'staging' OR NOT v_build.complete OR v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.reconciliation_required: only complete staging build may be published'
                        USING ERRCODE = 'P0001';
                END IF;

                UPDATE integration.aifina_settlement_projection_builds AS old_b
                SET state = 'withdrawn',
                    complete = false,
                    withdrawn_reason = 'replaced_by_verified_build',
                    updated_at = p_now
                WHERE old_b.account_id = p_account_id
                  AND old_b.company_id = p_company_id
                  AND old_b.org_id = v_build.org_id
                  AND old_b.external_system = v_build.external_system
                  AND old_b.role_scope = v_build.role_scope
                  AND old_b.direction_scope = v_build.direction_scope
                  AND old_b.state = 'published'
                  AND old_b.build_id <> p_build_id;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET state = 'published',
                    parity_verified_at = p_now,
                    published_at = p_now,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT p_build_id, 'published'::text;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_withdraw_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_reason text,
                p_problem_code text,
                p_purge_rows boolean,
                p_now timestamptz
            ) RETURNS TABLE (build_id uuid, state text, deleted_rows integer)
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_deleted integer := 0;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_withdraw_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_withdraw_v1'
                        USING ERRCODE = '42501';
                END IF;

                IF p_purge_rows THEN
                    DELETE FROM integration.aifina_settlement_projection_rows AS r
                    WHERE r.account_id = p_account_id
                      AND r.company_id = p_company_id
                      AND r.build_id = p_build_id;
                    GET DIAGNOSTICS v_deleted = ROW_COUNT;
                END IF;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET state = 'withdrawn',
                    complete = false,
                    cursor_stopped = true,
                    last_problem_code = p_problem_code,
                    withdrawn_reason = p_reason,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT p_build_id, 'withdrawn'::text, v_deleted;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_read_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_org_id text,
                p_external_system text,
                p_role_scope text,
                p_direction_scope text,
                p_policy_epoch integer,
                p_permission_version integer,
                p_assignment_epoch integer,
                p_consumer_restore_generation integer,
                p_now timestamptz
            ) RETURNS TABLE (
                build_id uuid,
                state text,
                complete boolean,
                settlement_version text,
                source_time_utc timestamptz,
                staleness_seconds bigint,
                policy_epoch integer,
                permission_version integer,
                assignment_epoch integer,
                mapping_version integer,
                last_event_id text,
                last_cursor text,
                withdrawn_reason text,
                rows_json jsonb
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_build integration.aifina_settlement_projection_builds%ROWTYPE;
                v_rows jsonb := '[]'::jsonb;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_read_v1'
                        USING ERRCODE = '42501';
                END IF;

                SELECT * INTO v_build
                FROM integration.aifina_settlement_projection_builds AS b
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.org_id = p_org_id
                  AND b.external_system = p_external_system
                  AND b.role_scope = p_role_scope
                  AND b.direction_scope = p_direction_scope
                  AND b.state = 'published'
                LIMIT 1;

                IF NOT FOUND THEN
                    RETURN;
                END IF;

                IF v_build.policy_epoch IS DISTINCT FROM p_policy_epoch
                    OR v_build.permission_version IS DISTINCT FROM p_permission_version
                    OR v_build.assignment_epoch IS DISTINCT FROM p_assignment_epoch
                    OR v_build.consumer_restore_generation IS DISTINCT FROM p_consumer_restore_generation
                THEN
                    RETURN;
                END IF;

                SELECT COALESCE(
                    pg_catalog.jsonb_agg(
                        pg_catalog.jsonb_build_object(
                            'rowKey', r.row_key,
                            'dealUuid', r.deal_uuid::text,
                            'invoiceId', r.invoice_id,
                            'currency', btrim(r.currency),
                            'documentStatus', r.document_status,
                            'settlementState', r.settlement_state,
                            'documentRevision', r.document_revision,
                            'settlementVersion', r.settlement_version,
                            'totalGross', pg_catalog.jsonb_build_object('minor', r.total_gross_minor::text, 'currency', btrim(r.currency)),
                            'paid', pg_catalog.jsonb_build_object('minor', r.paid_minor::text, 'currency', btrim(r.currency)),
                            'due', pg_catalog.jsonb_build_object('minor', r.due_minor::text, 'currency', btrim(r.currency)),
                            'openItemPresent', r.open_item_present,
                            'historyAvailable', r.history_available,
                            'discrepancyCode', r.discrepancy_code
                        )
                        ORDER BY r.deal_uuid ASC, r.invoice_id ASC, r.currency ASC
                    ),
                    '[]'::jsonb
                ) INTO v_rows
                FROM integration.aifina_settlement_projection_rows AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.build_id = v_build.build_id;

                RETURN QUERY SELECT
                    v_build.build_id,
                    v_build.state,
                    v_build.complete,
                    v_build.settlement_version,
                    v_build.source_time_utc,
                    CASE
                        WHEN v_build.source_time_utc IS NULL THEN NULL
                        ELSE GREATEST(0, pg_catalog.floor(EXTRACT(EPOCH FROM (p_now - v_build.source_time_utc)))::bigint)
                    END,
                    v_build.policy_epoch,
                    v_build.permission_version,
                    v_build.assignment_epoch,
                    v_build.mapping_version,
                    v_build.last_event_id,
                    v_build.last_cursor,
                    v_build.withdrawn_reason,
                    v_rows;
            END;
            $$;

            REVOKE ALL ON
                integration.aifina_settlement_projection_builds,
                integration.aifina_settlement_projection_rows,
                integration.aifina_settlement_projection_events
            FROM PUBLIC;

            REVOKE ALL ON FUNCTION
                integration.aifina_projection_begin_build_v1(uuid, uuid, uuid, text, text, text, text, text, text, text, integer, integer, integer, integer, integer, text, text, integer, integer, text, timestamptz),
                integration.aifina_projection_apply_snapshot_page_v1(uuid, uuid, uuid, text, bigint, text, text, text, text, timestamptz, boolean, text, jsonb, timestamptz),
                integration.aifina_projection_apply_change_page_v1(uuid, uuid, uuid, bigint, bigint, text, text, text, text, boolean, jsonb, timestamptz),
                integration.aifina_projection_get_build_rows_v1(uuid, uuid, uuid),
                integration.aifina_projection_publish_build_v1(uuid, uuid, uuid, timestamptz),
                integration.aifina_projection_withdraw_v1(uuid, uuid, uuid, text, text, boolean, timestamptz),
                integration.aifina_projection_read_v1(uuid, uuid, text, text, text, text, integer, integer, integer, integer, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_projection_begin_build_v1(uuid, uuid, uuid, text, text, text, text, text, text, text, integer, integer, integer, integer, integer, text, text, integer, integer, text, timestamptz),
                integration.aifina_projection_apply_snapshot_page_v1(uuid, uuid, uuid, text, bigint, text, text, text, text, timestamptz, boolean, text, jsonb, timestamptz),
                integration.aifina_projection_apply_change_page_v1(uuid, uuid, uuid, bigint, bigint, text, text, text, text, boolean, jsonb, timestamptz),
                integration.aifina_projection_get_build_rows_v1(uuid, uuid, uuid),
                integration.aifina_projection_publish_build_v1(uuid, uuid, uuid, timestamptz),
                integration.aifina_projection_withdraw_v1(uuid, uuid, uuid, text, text, boolean, timestamptz),
                integration.aifina_projection_read_v1(uuid, uuid, text, text, text, text, integer, integer, integer, integer, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_projection_read_v1(uuid, uuid, text, text, text, text, integer, integer, integer, integer, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_withdraw_v1(uuid, uuid, uuid, text, text, boolean, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_publish_build_v1(uuid, uuid, uuid, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_get_build_rows_v1(uuid, uuid, uuid);
            DROP FUNCTION IF EXISTS integration.aifina_projection_apply_change_page_v1(uuid, uuid, uuid, bigint, bigint, text, text, text, text, boolean, jsonb, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_apply_snapshot_page_v1(uuid, uuid, uuid, text, bigint, text, text, text, text, timestamptz, boolean, text, jsonb, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_begin_build_v1(uuid, uuid, uuid, text, text, text, text, text, text, text, integer, integer, integer, integer, integer, text, text, integer, integer, text, timestamptz);
            DROP TABLE IF EXISTS integration.aifina_settlement_projection_events;
            DROP TABLE IF EXISTS integration.aifina_settlement_projection_rows;
            DROP TABLE IF EXISTS integration.aifina_settlement_projection_builds;
            SQL);
    }
};
