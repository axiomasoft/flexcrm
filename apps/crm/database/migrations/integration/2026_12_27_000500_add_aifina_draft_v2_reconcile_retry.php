<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C50b — Additive expand migration for proven-absence single retry of fenced v2 draft intents
 * (`Z289`, `Z290`, `Z295`, `S01`, `S04`, `S06`, `S08`, `S09`).
 *
 * - Adds audit columns on `integration.aifina_sync_intents`: `reconcile_retry_count`,
 *   `absence_old_delivery_excluded`, `absence_writer_current`, `absence_partial_effects_count`.
 * - Adds `integration.aifina_authorize_and_claim_draft_retry_v2`, which atomically verifies:
 *   S08 tenant/company binding, non-blocking basis advisory lock, active lease + owner +
 *   `fence_token`, `delivery_state = 'uncertain'`, unconfirmed non-isolated basis link,
 *   zero key rotation (`o4`/`k4`/`h4`), fresh unused `absence_proof_ref`,
 *   `old_delivery_excluded = true`, `writer_current = true`, `partial_effects_count = 0`,
 *   and `retry_allowed = true` — then increments `fence_token` and claims `in_flight` in one tx.
 * - Hardens C46 `integration.aifina_authorize_draft_retry_v2` (same signature for N-1 compatibility)
 *   to also clear `lease_owner_id`/`delivery_paused_reason`, restrict to v2 draft intents, and
 *   refuse downgrading reconciled/conflict/isolated basis links.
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
                ADD COLUMN IF NOT EXISTS reconcile_retry_count integer NOT NULL DEFAULT 0
                    CHECK (reconcile_retry_count >= 0),
                ADD COLUMN IF NOT EXISTS absence_old_delivery_excluded boolean,
                ADD COLUMN IF NOT EXISTS absence_writer_current boolean,
                ADD COLUMN IF NOT EXISTS absence_partial_effects_count integer
                    CHECK (absence_partial_effects_count IS NULL OR absence_partial_effects_count >= 0);

            CREATE OR REPLACE FUNCTION integration.aifina_authorize_and_claim_draft_retry_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_intent_id uuid,
                p_worker_id text,
                p_expected_fence_token bigint,
                p_operation_id uuid,
                p_attempt_key text,
                p_body_digest_sha256 text,
                p_absence_proof_ref text,
                p_old_delivery_excluded boolean,
                p_writer_current boolean,
                p_partial_effects_count integer,
                p_retry_allowed boolean,
                p_now timestamptz,
                p_lease_until timestamptz
            ) RETURNS TABLE (
                authorized boolean,
                rejection_reason text,
                fence_token bigint,
                operation_id uuid,
                attempt_key char(64),
                body_digest_sha256 char(64),
                delivery_state text,
                link_state text,
                lease_owner_id text,
                locked_until timestamptz,
                attempt_count integer,
                reconcile_retry_count integer,
                target_doc_id text,
                cmd_receipt_id text
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_worker text;
                v_proof_ref text;
                v_lock_hash bigint;
                v_intent integration.aifina_sync_intents%ROWTYPE;
                v_link integration.aifina_basis_links_v2%ROWTYPE;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_authorize_and_claim_draft_retry_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_authorize_and_claim_draft_retry_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_worker := btrim(COALESCE(p_worker_id, ''));
                IF char_length(v_worker) = 0 THEN
                    RAISE EXCEPTION 'C50b worker_id must be non-empty'
                        USING ERRCODE = '22023';
                END IF;

                IF p_lease_until IS NULL OR p_lease_until <= p_now THEN
                    RAISE EXCEPTION 'C50b lease_until must be strictly greater than now'
                        USING ERRCODE = '22023';
                END IF;

                SELECT *
                  INTO v_intent
                  FROM integration.aifina_sync_intents AS s
                 WHERE s.id = p_intent_id
                   AND s.account_id = p_account_id
                   AND s.company_id = p_company_id
                   AND s.source_event_type = 'commerce.invoice.create_draft.v2'
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN QUERY SELECT
                        false, 'not_found'::text,
                        NULL::bigint, NULL::uuid, NULL::char(64), NULL::char(64),
                        NULL::text, NULL::text, NULL::text, NULL::timestamptz,
                        NULL::integer, NULL::integer, NULL::text, NULL::text;
                    RETURN;
                END IF;

                v_lock_hash := pg_catalog.hashtextextended(
                    p_account_id::text || '|' || p_company_id::text || '|' || v_intent.basis_key_sha256,
                    462026
                );
                IF NOT pg_catalog.pg_try_advisory_xact_lock(v_lock_hash) THEN
                    RETURN QUERY SELECT
                        false, 'basis_locked'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, NULL::text, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, NULL::text, NULL::text;
                    RETURN;
                END IF;

                SELECT *
                  INTO v_link
                  FROM integration.aifina_basis_links_v2 AS b
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = v_intent.basis_key_sha256
                 FOR UPDATE;

                IF v_intent.delivery_state = 'posted_confirmed'
                   OR v_link.link_state = 'reconciled'
                   OR v_link.target_doc_id IS NOT NULL THEN
                    RETURN QUERY SELECT
                        false, 'already_confirmed'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_link.link_state IN ('conflict', 'isolated_zero_targets', 'isolated_ambiguous_multiple') THEN
                    RETURN QUERY SELECT
                        false, 'link_state_blocked'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                v_proof_ref := btrim(COALESCE(p_absence_proof_ref, ''));
                IF char_length(v_proof_ref) = 0 THEN
                    RETURN QUERY SELECT
                        false, 'absence_unproven'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF p_retry_allowed IS DISTINCT FROM true THEN
                    RETURN QUERY SELECT
                        false, 'retry_not_allowed'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF p_old_delivery_excluded IS DISTINCT FROM true THEN
                    RETURN QUERY SELECT
                        false, 'old_delivery_not_excluded'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF p_writer_current IS DISTINCT FROM true THEN
                    RETURN QUERY SELECT
                        false, 'writer_not_current'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF p_partial_effects_count IS DISTINCT FROM 0 THEN
                    RETURN QUERY SELECT
                        false, 'partial_effects_present'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.delivery_state <> 'uncertain' THEN
                    RETURN QUERY SELECT
                        false, 'not_uncertain'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.fence_token IS DISTINCT FROM p_expected_fence_token THEN
                    RETURN QUERY SELECT
                        false, 'stale_fence_token'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.lease_owner_id IS DISTINCT FROM v_worker THEN
                    RETURN QUERY SELECT
                        false, 'owner_mismatch'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.locked_until IS NULL OR v_intent.locked_until <= p_now THEN
                    RETURN QUERY SELECT
                        false, 'lease_expired'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.operation_id IS DISTINCT FROM p_operation_id
                   OR btrim(v_intent.attempt_key) IS DISTINCT FROM btrim(COALESCE(p_attempt_key, ''))
                   OR btrim(v_intent.payload_jcs_sha256) IS DISTINCT FROM btrim(COALESCE(p_body_digest_sha256, '')) THEN
                    RETURN QUERY SELECT
                        false, 'key_rotation_forbidden'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.absence_proof_ref IS NOT NULL AND btrim(v_intent.absence_proof_ref) = v_proof_ref THEN
                    RETURN QUERY SELECT
                        false, 'absence_proof_already_consumed'::text,
                        v_intent.fence_token, v_intent.operation_id, v_intent.attempt_key, v_intent.payload_jcs_sha256,
                        v_intent.delivery_state, v_link.link_state, v_intent.lease_owner_id, v_intent.locked_until,
                        v_intent.attempt_count, v_intent.reconcile_retry_count, v_link.target_doc_id, v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                   SET delivery_state = 'in_flight',
                       fence_token = s.fence_token + 1,
                       lease_owner_id = v_worker,
                       locked_until = p_lease_until,
                       attempt_count = s.attempt_count + 1,
                       reconcile_retry_count = s.reconcile_retry_count + 1,
                       absence_proven_at = p_now,
                       absence_proof_ref = v_proof_ref,
                       absence_old_delivery_excluded = true,
                       absence_writer_current = true,
                       absence_partial_effects_count = 0,
                       last_error_code = NULL,
                       delivery_paused_reason = NULL,
                       updated_at = p_now
                 WHERE s.id = v_intent.id
                RETURNING * INTO v_intent;

                IF v_link.id IS NOT NULL THEN
                    UPDATE integration.aifina_basis_links_v2 AS b
                       SET link_state = 'in_flight',
                           updated_at = p_now
                     WHERE b.id = v_link.id
                       AND b.target_doc_id IS NULL
                       AND b.link_state NOT IN (
                           'reconciled',
                           'conflict',
                           'isolated_zero_targets',
                           'isolated_ambiguous_multiple'
                       )
                    RETURNING * INTO v_link;
                END IF;

                RETURN QUERY SELECT
                    true,
                    NULL::text,
                    v_intent.fence_token,
                    v_intent.operation_id,
                    v_intent.attempt_key,
                    v_intent.payload_jcs_sha256,
                    v_intent.delivery_state,
                    COALESCE(v_link.link_state, 'in_flight'::text),
                    v_intent.lease_owner_id,
                    v_intent.locked_until,
                    v_intent.attempt_count,
                    v_intent.reconcile_retry_count,
                    v_link.target_doc_id,
                    v_link.cmd_receipt_id;
            END;
            $$;

            -- Harden C46 RPC (same signature) to stay aligned with C50a/C50b lease & link guards.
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
                v_link integration.aifina_basis_links_v2%ROWTYPE;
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
                   AND s.source_event_type = 'commerce.invoice.create_draft.v2'
                   AND s.basis_key_sha256 = p_basis_key_sha256
                   AND s.operation_id = p_operation_id
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'C46 intent not found for basis % and operation %',
                        p_basis_key_sha256, p_operation_id
                        USING ERRCODE = 'P0002';
                END IF;

                SELECT *
                  INTO v_link
                  FROM integration.aifina_basis_links_v2 AS b
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = p_basis_key_sha256
                 FOR UPDATE;

                IF v_intent.delivery_state NOT IN ('uncertain', 'pending') THEN
                    RAISE EXCEPTION 'C46 retry forbidden in delivery_state %', v_intent.delivery_state
                        USING ERRCODE = '23505';
                END IF;

                IF v_link.link_state IN ('reconciled', 'conflict', 'isolated_zero_targets', 'isolated_ambiguous_multiple')
                   OR v_link.target_doc_id IS NOT NULL THEN
                    RAISE EXCEPTION 'C46 retry forbidden in link_state %', COALESCE(v_link.link_state, 'reconciled')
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
                       absence_proof_ref = btrim(p_absence_proof_ref),
                       last_error_code = NULL,
                       delivery_paused_reason = NULL,
                       lease_owner_id = NULL,
                       locked_until = NULL,
                       updated_at = p_now
                 WHERE s.id = v_intent.id
                RETURNING * INTO v_intent;

                IF v_link.id IS NOT NULL THEN
                    UPDATE integration.aifina_basis_links_v2 AS b
                       SET link_state = 'ready',
                           updated_at = p_now
                     WHERE b.id = v_link.id
                       AND b.target_doc_id IS NULL
                       AND b.link_state NOT IN (
                           'reconciled',
                           'conflict',
                           'isolated_zero_targets',
                           'isolated_ambiguous_multiple'
                       );
                END IF;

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
                integration.aifina_authorize_and_claim_draft_retry_v2(uuid, uuid, uuid, text, bigint, uuid, text, text, text, boolean, boolean, integer, boolean, timestamptz, timestamptz),
                integration.aifina_authorize_draft_retry_v2(uuid, uuid, text, uuid, text, text, bigint, text, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_authorize_and_claim_draft_retry_v2(uuid, uuid, uuid, text, bigint, uuid, text, text, text, boolean, boolean, integer, boolean, timestamptz, timestamptz),
                integration.aifina_authorize_draft_retry_v2(uuid, uuid, text, uuid, text, text, bigint, text, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_authorize_and_claim_draft_retry_v2(uuid, uuid, uuid, text, bigint, uuid, text, text, text, boolean, boolean, integer, boolean, timestamptz, timestamptz);
            ALTER TABLE integration.aifina_sync_intents
                DROP COLUMN IF EXISTS absence_partial_effects_count,
                DROP COLUMN IF EXISTS absence_writer_current,
                DROP COLUMN IF EXISTS absence_old_delivery_excluded,
                DROP COLUMN IF EXISTS reconcile_retry_count;
            SQL);
    }
};
