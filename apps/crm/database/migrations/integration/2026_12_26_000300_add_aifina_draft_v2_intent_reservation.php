<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C46 — Additive expand migration enabling atomic v2 draft intent reservation
 * (`integration.aifina_sync_intents` + `integration.aifina_basis_links_v2`) under a
 * non-blocking transaction-scoped lock on permanent basis `B` (`S01`, `S04`, `S05`, `S08`, `S09`).
 *
 * Preserves all v1 `source_event_type` values and RPCs unchanged for N-1 compatibility.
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
            ALTER TABLE integration.aifina_sync_intents
                ADD COLUMN IF NOT EXISTS basis_key_sha256 char(64) COLLATE "C"
                    CHECK (basis_key_sha256 IS NULL OR basis_key_sha256 ~ '^[0-9a-f]{64}$'),
                ADD COLUMN IF NOT EXISTS attempt_key char(64) COLLATE "C"
                    CHECK (attempt_key IS NULL OR attempt_key ~ '^[0-9a-f]{64}$'),
                ADD COLUMN IF NOT EXISTS leader_mode text COLLATE "C"
                    CHECK (leader_mode IS NULL OR leader_mode IN ('command', 'event')),
                ADD COLUMN IF NOT EXISTS delegation_ref text COLLATE "C",
                ADD COLUMN IF NOT EXISTS snapshot_revision integer
                    CHECK (snapshot_revision IS NULL OR snapshot_revision >= 1),
                ADD COLUMN IF NOT EXISTS admission_crm_policy_epoch integer
                    CHECK (admission_crm_policy_epoch IS NULL OR admission_crm_policy_epoch >= 1),
                ADD COLUMN IF NOT EXISTS admission_aifina_policy_epoch integer
                    CHECK (admission_aifina_policy_epoch IS NULL OR admission_aifina_policy_epoch >= 1),
                ADD COLUMN IF NOT EXISTS admission_mapping_version integer
                    CHECK (admission_mapping_version IS NULL OR admission_mapping_version >= 1),
                ADD COLUMN IF NOT EXISTS admission_assignment_epoch integer
                    CHECK (admission_assignment_epoch IS NULL OR admission_assignment_epoch >= 1),
                ADD COLUMN IF NOT EXISTS admission_app_seat_epoch integer
                    CHECK (admission_app_seat_epoch IS NULL OR admission_app_seat_epoch >= 1),
                ADD COLUMN IF NOT EXISTS admission_jti text COLLATE "C",
                ADD COLUMN IF NOT EXISTS absence_proven_at timestamptz,
                ADD COLUMN IF NOT EXISTS absence_proof_ref text COLLATE "C";

            DO $$
            DECLARE
                v_conname text;
            BEGIN
                SELECT c.conname
                  INTO v_conname
                  FROM pg_catalog.pg_constraint AS c
                  JOIN pg_catalog.pg_class AS t ON t.oid = c.conrelid
                  JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace
                 WHERE n.nspname = 'integration'
                   AND t.relname = 'aifina_sync_intents'
                   AND c.contype = 'c'
                   AND pg_catalog.pg_get_constraintdef(c.oid) LIKE '%source_event_type%';

                IF v_conname IS NOT NULL THEN
                    EXECUTE pg_catalog.format('ALTER TABLE integration.aifina_sync_intents DROP CONSTRAINT %I', v_conname);
                END IF;
            END;
            $$;

            ALTER TABLE integration.aifina_sync_intents
                ADD CONSTRAINT chk_aifina_sync_intents_source_event_type_v2
                    CHECK (source_event_type IN (
                        'core.finance.document_ready.v1',
                        'billing.subledger.journal_ready.v1',
                        'legacy.account62.export.v1',
                        'commerce.invoice.create_draft.v2'
                    ));

            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1
                      FROM pg_catalog.pg_constraint AS c
                      JOIN pg_catalog.pg_class AS t ON t.oid = c.conrelid
                      JOIN pg_catalog.pg_namespace AS n ON n.oid = t.relnamespace
                     WHERE n.nspname = 'integration'
                       AND t.relname = 'aifina_sync_intents'
                       AND c.conname = 'chk_aifina_sync_intents_event_delegation_v2'
                ) THEN
                    ALTER TABLE integration.aifina_sync_intents
                        ADD CONSTRAINT chk_aifina_sync_intents_event_delegation_v2
                            CHECK (
                                leader_mode IS DISTINCT FROM 'event'
                                OR (delegation_ref IS NOT NULL AND char_length(btrim(delegation_ref)) >= 1)
                            );
                END IF;
            END;
            $$;

            CREATE UNIQUE INDEX IF NOT EXISTS uq_aifina_intents_basis_v2
                ON integration.aifina_sync_intents (account_id, company_id, basis_key_sha256)
                WHERE basis_key_sha256 IS NOT NULL;

            CREATE OR REPLACE FUNCTION integration.aifina_reserve_draft_intent_v2(
                p_intent_id uuid,
                p_link_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_installation_id text,
                p_environment text,
                p_tenant_org_id text,
                p_external_system text,
                p_source_kind text,
                p_source_id text,
                p_target_kind text,
                p_settlement_part_id text,
                p_basis_key_sha256 text,
                p_operation_id uuid,
                p_attempt_key text,
                p_body_digest_sha256 text,
                p_snapshot_revision integer,
                p_leader_mode text,
                p_incoming_role text,
                p_delegation_ref text,
                p_accounting_account_code text,
                p_total_net_minor bigint,
                p_total_vat_minor bigint,
                p_total_gross_minor bigint,
                p_payload_jcs jsonb,
                p_crm_policy_epoch integer,
                p_aifina_policy_epoch integer,
                p_mapping_version integer,
                p_assignment_epoch integer,
                p_app_seat_epoch integer,
                p_admission_jti text,
                p_now timestamptz
            ) RETURNS TABLE (
                reserved boolean,
                outcome text,
                intent_id uuid,
                link_id uuid,
                operation_id uuid,
                attempt_key char(64),
                body_digest_sha256 char(64),
                snapshot_revision integer,
                delivery_state text,
                link_state text,
                fence_token bigint,
                target_doc_id text,
                cursor_seq bigint
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_lock_hash bigint;
                v_basis integration.aifina_basis_links_v2%ROWTYPE;
                v_intent integration.aifina_sync_intents%ROWTYPE;
                v_source_ref text;
                v_origin text;
                v_has_legacy boolean;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_reserve_draft_intent_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_reserve_draft_intent_v2'
                        USING ERRCODE = '42501';
                END IF;

                IF p_target_kind IS DISTINCT FROM 'commercial_invoice_draft' THEN
                    RAISE EXCEPTION 'C46 unsupported target_kind % (UPD_503 prohibited without approval)', p_target_kind
                        USING ERRCODE = '22023';
                END IF;

                IF p_leader_mode NOT IN ('command', 'event') THEN
                    RAISE EXCEPTION 'C46 invalid leader_mode %', COALESCE(p_leader_mode, 'NULL')
                        USING ERRCODE = '22023';
                END IF;

                IF p_incoming_role IS DISTINCT FROM p_leader_mode THEN
                    -- Follower arrival: zero new basis links, zero intents, zero outbox entries.
                    RETURN QUERY SELECT
                        false,
                        'follower_ignored'::text,
                        NULL::uuid,
                        NULL::uuid,
                        NULL::uuid,
                        NULL::char(64),
                        NULL::char(64),
                        NULL::integer,
                        NULL::text,
                        NULL::text,
                        NULL::bigint,
                        NULL::text,
                        NULL::bigint;
                    RETURN;
                END IF;

                IF p_leader_mode = 'event' AND (p_delegation_ref IS NULL OR char_length(btrim(p_delegation_ref)) = 0) THEN
                    RAISE EXCEPTION 'C46 background event mode requires non-empty delegation_ref'
                        USING ERRCODE = '42501';
                END IF;

                IF p_total_gross_minor <> p_total_net_minor + p_total_vat_minor THEN
                    RAISE EXCEPTION 'C46 money arithmetic mismatch (% <> % + %)',
                        p_total_gross_minor, p_total_net_minor, p_total_vat_minor
                        USING ERRCODE = '22023';
                END IF;

                -- S01/S09: non-blocking transaction-scoped lock keyed by permanent basis B.
                v_lock_hash := pg_catalog.hashtextextended(
                    p_account_id::text || '|' || p_company_id::text || '|' || p_basis_key_sha256,
                    462026
                );
                IF NOT pg_catalog.pg_try_advisory_xact_lock(v_lock_hash) THEN
                    RAISE EXCEPTION 'C46 basis % is currently locked by another reservation transaction',
                        p_basis_key_sha256
                        USING ERRCODE = '55P03';
                END IF;

                SELECT *
                  INTO v_basis
                  FROM integration.aifina_basis_links_v2 AS b
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = p_basis_key_sha256
                 FOR UPDATE;

                IF FOUND AND v_basis.link_state IN ('isolated_zero_targets', 'isolated_ambiguous_multiple', 'conflict') THEN
                    RAISE EXCEPTION 'C46 basis % is blocked in state % (requires manual resolution)',
                        p_basis_key_sha256, v_basis.link_state
                        USING ERRCODE = '23505';
                END IF;

                SELECT *
                  INTO v_intent
                  FROM integration.aifina_sync_intents AS s
                 WHERE s.account_id = p_account_id
                   AND s.company_id = p_company_id
                   AND (
                       s.basis_key_sha256 = p_basis_key_sha256
                       OR s.idempotency_key = p_attempt_key
                   )
                 FOR UPDATE;

                IF FOUND THEN
                    IF v_intent.basis_key_sha256 IS DISTINCT FROM p_basis_key_sha256 THEN
                        RAISE EXCEPTION 'C46 attempt_key % already bound to another basis', p_attempt_key
                            USING ERRCODE = '23505';
                    END IF;

                    IF v_intent.attempt_key = p_attempt_key
                       AND v_intent.payload_jcs_sha256 = p_body_digest_sha256
                       AND v_intent.snapshot_revision = p_snapshot_revision THEN
                        RETURN QUERY SELECT
                            false,
                            'existing_attempt'::text,
                            v_intent.id,
                            v_basis.id,
                            v_intent.operation_id,
                            v_intent.attempt_key,
                            v_intent.payload_jcs_sha256,
                            v_intent.snapshot_revision,
                            v_intent.delivery_state,
                            COALESCE(v_basis.link_state, 'ready'),
                            v_intent.fence_token,
                            v_basis.target_doc_id,
                            v_intent.cursor_seq;
                        RETURN;
                    END IF;

                    IF v_intent.attempt_key = p_attempt_key
                       AND v_intent.payload_jcs_sha256 IS DISTINCT FROM p_body_digest_sha256 THEN
                        RAISE EXCEPTION 'C46 payload digest conflict for attempt_key % (existing %, incoming %)',
                            p_attempt_key, v_intent.payload_jcs_sha256, p_body_digest_sha256
                            USING ERRCODE = '23505';
                    END IF;

                    RAISE EXCEPTION 'C46 occupied basis % revision conflict (existing rev %, incoming rev %)',
                        p_basis_key_sha256,
                        COALESCE(v_intent.snapshot_revision, 0),
                        p_snapshot_revision
                        USING ERRCODE = '23505';
                END IF;

                IF v_basis.id IS NOT NULL THEN
                    IF v_basis.link_state = 'reconciled' THEN
                        IF v_basis.attempt_key = p_attempt_key
                           AND v_basis.body_digest_sha256 = p_body_digest_sha256
                           AND v_basis.snapshot_revision = p_snapshot_revision THEN
                            RETURN QUERY SELECT
                                false,
                                'existing_attempt'::text,
                                NULL::uuid,
                                v_basis.id,
                                v_basis.operation_id,
                                v_basis.attempt_key,
                                v_basis.body_digest_sha256,
                                v_basis.snapshot_revision,
                                'posted_confirmed'::text,
                                v_basis.link_state,
                                0::bigint,
                                v_basis.target_doc_id,
                                NULL::bigint;
                            RETURN;
                        END IF;
                        RAISE EXCEPTION 'C46 basis % already reconciled with target %',
                            p_basis_key_sha256, COALESCE(v_basis.target_doc_id, 'NULL')
                            USING ERRCODE = '23505';
                    END IF;

                    IF v_basis.link_state IN ('in_flight', 'unknown') THEN
                        RETURN QUERY SELECT
                            false,
                            'existing_attempt'::text,
                            NULL::uuid,
                            v_basis.id,
                            v_basis.operation_id,
                            v_basis.attempt_key,
                            v_basis.body_digest_sha256,
                            v_basis.snapshot_revision,
                            CASE WHEN v_basis.link_state = 'unknown' THEN 'uncertain' ELSE 'in_flight' END,
                            v_basis.link_state,
                            0::bigint,
                            v_basis.target_doc_id,
                            NULL::bigint;
                        RETURN;
                    END IF;
                END IF;

                v_source_ref := p_source_kind || ':' || p_source_id;

                -- Refuse reservation if an unmigrated legacy v1 entity link already exists for this exact source.
                IF v_basis.id IS NULL THEN
                    SELECT EXISTS (
                        SELECT 1
                          FROM integration.aifina_entity_links AS l
                         WHERE l.account_id = p_account_id
                           AND l.company_id = p_company_id
                           AND l.local_entity_ref = v_source_ref
                    ) INTO v_has_legacy;

                    IF v_has_legacy THEN
                        RAISE EXCEPTION 'C46 unmigrated legacy link exists for source % (run C45c backfill first)',
                            v_source_ref
                            USING ERRCODE = '23505';
                    END IF;
                END IF;

                v_origin := CASE WHEN p_leader_mode = 'event' THEN 'v2_event' ELSE 'v2_command' END;

                IF v_basis.id IS NULL THEN
                    INSERT INTO integration.aifina_basis_links_v2 (
                        id, account_id, company_id, installation_id, environment, tenant_org_id,
                        external_system, source_kind, source_id, target_kind, settlement_part_id,
                        basis_key_sha256, target_doc_id, legacy_external_entity_id, cmd_receipt_id,
                        snapshot_revision, attempt_key, body_digest_sha256, operation_id,
                        link_state, origin, evidence_ref, isolation_reason, owner_role,
                        legacy_write_frozen, created_at, updated_at
                    ) VALUES (
                        p_link_id, p_account_id, p_company_id, p_installation_id, p_environment, p_tenant_org_id,
                        p_external_system, p_source_kind, p_source_id, p_target_kind, p_settlement_part_id,
                        p_basis_key_sha256, NULL, NULL, NULL,
                        p_snapshot_revision, p_attempt_key, p_body_digest_sha256, p_operation_id,
                        'ready', v_origin, NULL, NULL, NULL,
                        true, p_now, p_now
                    )
                    RETURNING * INTO v_basis;
                ELSE
                    UPDATE integration.aifina_basis_links_v2 AS b
                       SET snapshot_revision = p_snapshot_revision,
                           attempt_key = p_attempt_key,
                           body_digest_sha256 = p_body_digest_sha256,
                           operation_id = p_operation_id,
                           link_state = 'ready',
                           origin = v_origin,
                           legacy_write_frozen = true,
                           updated_at = p_now
                     WHERE b.id = v_basis.id
                    RETURNING * INTO v_basis;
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
                    basis_key_sha256,
                    attempt_key,
                    leader_mode,
                    delegation_ref,
                    snapshot_revision,
                    admission_crm_policy_epoch,
                    admission_aifina_policy_epoch,
                    admission_mapping_version,
                    admission_assignment_epoch,
                    admission_app_seat_epoch,
                    admission_jti,
                    created_at,
                    updated_at
                ) VALUES (
                    p_intent_id,
                    p_account_id,
                    p_company_id,
                    p_operation_id,
                    p_attempt_key,
                    'commerce.invoice.create_draft.v2',
                    v_source_ref,
                    p_snapshot_revision,
                    p_accounting_account_code,
                    p_total_net_minor,
                    p_total_vat_minor,
                    p_total_gross_minor,
                    p_payload_jcs,
                    p_body_digest_sha256,
                    'pending',
                    0,
                    0,
                    p_basis_key_sha256,
                    p_attempt_key,
                    p_leader_mode,
                    p_delegation_ref,
                    p_snapshot_revision,
                    p_crm_policy_epoch,
                    p_aifina_policy_epoch,
                    p_mapping_version,
                    p_assignment_epoch,
                    p_app_seat_epoch,
                    p_admission_jti,
                    p_now,
                    p_now
                )
                RETURNING * INTO v_intent;

                RETURN QUERY SELECT
                    true,
                    'reserved'::text,
                    v_intent.id,
                    v_basis.id,
                    v_intent.operation_id,
                    v_intent.attempt_key,
                    v_intent.payload_jcs_sha256,
                    v_intent.snapshot_revision,
                    v_intent.delivery_state,
                    v_basis.link_state,
                    v_intent.fence_token,
                    v_basis.target_doc_id,
                    v_intent.cursor_seq;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_mark_draft_intent_state_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_basis_key_sha256 text,
                p_operation_id uuid,
                p_expected_fence_token bigint,
                p_next_delivery_state text,
                p_next_link_state text,
                p_error_code text,
                p_target_doc_id text,
                p_cmd_receipt_id text,
                p_now timestamptz
            ) RETURNS TABLE (
                updated boolean,
                fence_token bigint,
                delivery_state text,
                link_state text
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_intent integration.aifina_sync_intents%ROWTYPE;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_mark_draft_intent_state_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_mark_draft_intent_state_v2'
                        USING ERRCODE = '42501';
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                   SET delivery_state = p_next_delivery_state,
                       fence_token = s.fence_token + 1,
                       attempt_count = CASE WHEN p_next_delivery_state = 'in_flight' THEN s.attempt_count + 1 ELSE s.attempt_count END,
                       last_error_code = p_error_code,
                       locked_until = NULL,
                       updated_at = p_now
                 WHERE s.account_id = p_account_id
                   AND s.company_id = p_company_id
                   AND s.basis_key_sha256 = p_basis_key_sha256
                   AND s.operation_id = p_operation_id
                   AND s.fence_token = p_expected_fence_token
                RETURNING * INTO v_intent;

                IF NOT FOUND THEN
                    RETURN QUERY SELECT false, NULL::bigint, NULL::text, NULL::text;
                    RETURN;
                END IF;

                UPDATE integration.aifina_basis_links_v2 AS b
                   SET link_state = p_next_link_state,
                       target_doc_id = COALESCE(b.target_doc_id, p_target_doc_id),
                       cmd_receipt_id = COALESCE(b.cmd_receipt_id, p_cmd_receipt_id),
                       isolation_reason = CASE
                           WHEN p_next_link_state = 'conflict' THEN COALESCE(p_error_code, b.isolation_reason, 'conflict')
                           WHEN p_next_link_state = 'reconciled' THEN NULL
                           ELSE b.isolation_reason
                       END,
                       owner_role = CASE
                           WHEN p_next_link_state = 'conflict' THEN COALESCE(b.owner_role, 'Commerce+Bridges')
                           ELSE b.owner_role
                       END,
                       updated_at = p_now
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = p_basis_key_sha256;

                RETURN QUERY SELECT true, v_intent.fence_token, v_intent.delivery_state, p_next_link_state;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_authorize_draft_retry_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_basis_key_sha256 text,
                p_operation_id uuid,
                p_attempt_key text,
                p_body_digest_sha256 text,
                p_expected_fence_token bigint,
                p_absence_proof_ref text,
                p_now timestamptz
            ) RETURNS TABLE (
                authorized boolean,
                fence_token bigint,
                operation_id uuid,
                attempt_key char(64),
                body_digest_sha256 char(64),
                delivery_state text,
                link_state text
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_lock_hash bigint;
                v_intent integration.aifina_sync_intents%ROWTYPE;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_authorize_draft_retry_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_authorize_draft_retry_v2'
                        USING ERRCODE = '42501';
                END IF;

                IF p_absence_proof_ref IS NULL OR char_length(btrim(p_absence_proof_ref)) = 0 THEN
                    RAISE EXCEPTION 'C46 retry forbidden while remote effect absence is unproven'
                        USING ERRCODE = '42501';
                END IF;

                v_lock_hash := pg_catalog.hashtextextended(
                    p_account_id::text || '|' || p_company_id::text || '|' || p_basis_key_sha256,
                    462026
                );
                IF NOT pg_catalog.pg_try_advisory_xact_lock(v_lock_hash) THEN
                    RAISE EXCEPTION 'C46 basis % is currently locked by another transaction', p_basis_key_sha256
                        USING ERRCODE = '55P03';
                END IF;

                SELECT *
                  INTO v_intent
                  FROM integration.aifina_sync_intents AS s
                 WHERE s.account_id = p_account_id
                   AND s.company_id = p_company_id
                   AND s.basis_key_sha256 = p_basis_key_sha256
                   AND s.operation_id = p_operation_id
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'C46 intent not found for basis % and operation %',
                        p_basis_key_sha256, p_operation_id
                        USING ERRCODE = 'P0002';
                END IF;

                IF v_intent.delivery_state NOT IN ('uncertain', 'pending') THEN
                    RAISE EXCEPTION 'C46 retry forbidden in delivery_state %', v_intent.delivery_state
                        USING ERRCODE = '23505';
                END IF;

                IF v_intent.fence_token IS DISTINCT FROM p_expected_fence_token THEN
                    RAISE EXCEPTION 'C46 stale fence_token % (expected %); old delivery not excluded',
                        p_expected_fence_token, v_intent.fence_token
                        USING ERRCODE = '40001';
                END IF;

                IF v_intent.attempt_key IS DISTINCT FROM p_attempt_key
                   OR v_intent.payload_jcs_sha256 IS DISTINCT FROM p_body_digest_sha256 THEN
                    RAISE EXCEPTION 'C46 retry must preserve original attempt_key and body_digest_sha256'
                        USING ERRCODE = '23505';
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                   SET delivery_state = 'pending',
                       fence_token = s.fence_token + 1,
                       absence_proven_at = p_now,
                       absence_proof_ref = p_absence_proof_ref,
                       last_error_code = NULL,
                       locked_until = NULL,
                       updated_at = p_now
                 WHERE s.id = v_intent.id
                RETURNING * INTO v_intent;

                UPDATE integration.aifina_basis_links_v2 AS b
                   SET link_state = 'ready',
                       updated_at = p_now
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = p_basis_key_sha256;

                RETURN QUERY SELECT
                    true,
                    v_intent.fence_token,
                    v_intent.operation_id,
                    v_intent.attempt_key,
                    v_intent.payload_jcs_sha256,
                    v_intent.delivery_state,
                    'ready'::text;
            END;
            $$;

            REVOKE ALL ON FUNCTION
                integration.aifina_reserve_draft_intent_v2(uuid, uuid, uuid, uuid, text, text, text, text, text, text, text, text, text, uuid, text, text, integer, text, text, text, text, bigint, bigint, bigint, jsonb, integer, integer, integer, integer, integer, text, timestamptz),
                integration.aifina_mark_draft_intent_state_v2(uuid, uuid, text, uuid, bigint, text, text, text, text, text, timestamptz),
                integration.aifina_authorize_draft_retry_v2(uuid, uuid, text, uuid, text, text, bigint, text, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_reserve_draft_intent_v2(uuid, uuid, uuid, uuid, text, text, text, text, text, text, text, text, text, uuid, text, text, integer, text, text, text, text, bigint, bigint, bigint, jsonb, integer, integer, integer, integer, integer, text, timestamptz),
                integration.aifina_mark_draft_intent_state_v2(uuid, uuid, text, uuid, bigint, text, text, text, text, text, timestamptz),
                integration.aifina_authorize_draft_retry_v2(uuid, uuid, text, uuid, text, text, bigint, text, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_authorize_draft_retry_v2(uuid, uuid, text, uuid, text, text, bigint, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_mark_draft_intent_state_v2(uuid, uuid, text, uuid, bigint, text, text, text, text, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_reserve_draft_intent_v2(uuid, uuid, uuid, uuid, text, text, text, text, text, text, text, text, text, uuid, text, text, integer, text, text, text, text, bigint, bigint, bigint, jsonb, integer, integer, integer, integer, integer, text, timestamptz);
            DROP INDEX IF EXISTS integration.uq_aifina_intents_basis_v2;
            ALTER TABLE integration.aifina_sync_intents
                DROP CONSTRAINT IF EXISTS chk_aifina_sync_intents_event_delegation_v2,
                DROP CONSTRAINT IF EXISTS chk_aifina_sync_intents_source_event_type_v2,
                DROP COLUMN IF EXISTS absence_proof_ref,
                DROP COLUMN IF EXISTS absence_proven_at,
                DROP COLUMN IF EXISTS admission_jti,
                DROP COLUMN IF EXISTS admission_app_seat_epoch,
                DROP COLUMN IF EXISTS admission_assignment_epoch,
                DROP COLUMN IF EXISTS admission_mapping_version,
                DROP COLUMN IF EXISTS admission_aifina_policy_epoch,
                DROP COLUMN IF EXISTS admission_crm_policy_epoch,
                DROP COLUMN IF EXISTS snapshot_revision,
                DROP COLUMN IF EXISTS delegation_ref,
                DROP COLUMN IF EXISTS leader_mode,
                DROP COLUMN IF EXISTS attempt_key,
                DROP COLUMN IF EXISTS basis_key_sha256;
            ALTER TABLE integration.aifina_sync_intents
                ADD CONSTRAINT chk_aifina_sync_intents_source_event_type_v1
                    CHECK (source_event_type IN (
                        'core.finance.document_ready.v1',
                        'billing.subledger.journal_ready.v1',
                        'legacy.account62.export.v1'
                    ));
            SQL);
    }
};
