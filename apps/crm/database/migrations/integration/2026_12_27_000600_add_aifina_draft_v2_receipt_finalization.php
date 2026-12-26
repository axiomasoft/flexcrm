<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C51 — Additive expand migration for atomic receipt `q4` verification and draft link
 * finalization (`D -> d`) without falsely marking accounting posting (`posted_confirmed`).
 *
 * Guarantees (`S01`, `S06`, `S07`, `S08`, `S09`, `Z288`, `Z289`, `Z290`, `Z291`, `Z293`):
 * - Adds nullable audit columns on `integration.aifina_basis_links_v2`: `target_doc_state`,
 *   `target_doc_version`, `receipt_schema_version`, `receipt_reconciled_at`, `receipt_source`.
 * - Adds `integration.aifina_finalize_draft_receipt_v2`, which in a single local transaction:
 *   1. Enforces `S08` tenant & active company binding (`42501` on mismatch).
 *   2. Acquires a non-blocking transaction advisory lock on permanent basis `B` (`S01`/`S09`).
 *   3. Verifies schema version `2.0`, draft state (`DRAFT`/`draft`, never `posted`),
 *      `documentVersion >= 1`, typed `doc_...` / `rcp_...` identifiers, and frozen
 *      `(O, D, B, k4, h4)` against the persisted intent and basis link.
 *   4. Rejects conflicting targets on already-reconciled or foreign bases, and returns an
 *      idempotent replay result when the exact same `(B, O, D, k4, h4, d, q4)` is re-submitted.
 *   5. Enforces current worker lease ownership (`fence_token`, `lease_owner_id`, `locked_until > p_now`).
 *   6. Atomically records `link_state = 'reconciled'`, `target_doc_id = d`, `cmd_receipt_id = q4`,
 *      `legacy_write_frozen = true`, and completes `o4` in `delivery_state = 'delivered_awaiting_posting'`
 *      (NEVER `posted_confirmed`).
 * - Hardens `aifina_apply_draft_fenced_outcome_v2`, `aifina_authorize_and_claim_draft_retry_v2`,
 *   and `aifina_reserve_draft_intent_v2` (preserving exact N-1 signatures) so v2 draft creation
 *   intents never transition to `posted_confirmed` and treat `delivered_awaiting_posting` as
 *   already completed.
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
            ALTER TABLE integration.aifina_basis_links_v2
                ADD COLUMN IF NOT EXISTS target_doc_state text COLLATE "C"
                    CHECK (target_doc_state IS NULL OR target_doc_state IN ('DRAFT', 'draft')),
                ADD COLUMN IF NOT EXISTS target_doc_version integer
                    CHECK (target_doc_version IS NULL OR target_doc_version >= 1),
                ADD COLUMN IF NOT EXISTS receipt_schema_version text COLLATE "C"
                    CHECK (receipt_schema_version IS NULL OR receipt_schema_version = '2.0'),
                ADD COLUMN IF NOT EXISTS receipt_reconciled_at timestamptz,
                ADD COLUMN IF NOT EXISTS receipt_source text COLLATE "C"
                    CHECK (receipt_source IS NULL OR receipt_source IN ('c49a_command', 'c49b_query'));

            CREATE OR REPLACE FUNCTION integration.aifina_finalize_draft_receipt_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_intent_id uuid,
                p_worker_id text,
                p_expected_fence_token bigint,
                p_expected_tenant_org_id text,
                p_expected_deal_id uuid,
                p_expected_basis_key_sha256 text,
                p_expected_attempt_key text,
                p_expected_body_digest_sha256 text,
                p_receipt_schema_version text,
                p_target_doc_id text,
                p_cmd_receipt_id text,
                p_target_doc_state text,
                p_target_doc_version integer,
                p_receipt_source text,
                p_now timestamptz
            ) RETURNS TABLE (
                applied boolean,
                idempotent_replay boolean,
                rejection_reason text,
                current_fence_token bigint,
                current_delivery_state text,
                current_link_state text,
                target_doc_id text,
                cmd_receipt_id text,
                target_doc_state text,
                target_doc_version integer,
                legacy_write_frozen boolean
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
                v_target_doc_id text;
                v_cmd_receipt_id text;
                v_target_doc_state text;
                v_lock_hash bigint;
                v_intent integration.aifina_sync_intents%ROWTYPE;
                v_link integration.aifina_basis_links_v2%ROWTYPE;
                v_frozen_deal_id text;
                v_other_basis_exists boolean;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_finalize_draft_receipt_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_finalize_draft_receipt_v2'
                        USING ERRCODE = '42501';
                END IF;

                IF p_receipt_source NOT IN ('c49a_command', 'c49b_query') THEN
                    RAISE EXCEPTION 'C51 unsupported receipt_source %', COALESCE(p_receipt_source, 'NULL')
                        USING ERRCODE = '22023';
                END IF;

                v_worker := btrim(COALESCE(p_worker_id, ''));
                v_target_doc_id := btrim(COALESCE(p_target_doc_id, ''));
                v_cmd_receipt_id := btrim(COALESCE(p_cmd_receipt_id, ''));
                v_target_doc_state := btrim(COALESCE(p_target_doc_state, ''));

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
                        false, false, 'not_found'::text,
                        NULL::bigint, NULL::text, NULL::text,
                        NULL::text, NULL::text, NULL::text, NULL::integer, NULL::boolean;
                    RETURN;
                END IF;

                v_lock_hash := pg_catalog.hashtextextended(
                    p_account_id::text || '|' || p_company_id::text || '|' || v_intent.basis_key_sha256,
                    462026
                );
                IF NOT pg_catalog.pg_try_advisory_xact_lock(v_lock_hash) THEN
                    RETURN QUERY SELECT
                        false, false, 'basis_locked'::text,
                        v_intent.fence_token, v_intent.delivery_state, NULL::text,
                        NULL::text, NULL::text, NULL::text, NULL::integer, NULL::boolean;
                    RETURN;
                END IF;

                SELECT *
                  INTO v_link
                  FROM integration.aifina_basis_links_v2 AS b
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = v_intent.basis_key_sha256
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN QUERY SELECT
                        false, false, 'basis_link_not_found'::text,
                        v_intent.fence_token, v_intent.delivery_state, NULL::text,
                        NULL::text, NULL::text, NULL::text, NULL::integer, NULL::boolean;
                    RETURN;
                END IF;

                -- Fail-closed receipt format & draft-only state checks (NEVER posted_confirmed).
                IF p_receipt_schema_version IS DISTINCT FROM '2.0' THEN
                    RETURN QUERY SELECT
                        false, false, 'invalid_schema_version'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF v_target_doc_state NOT IN ('DRAFT', 'draft') THEN
                    RETURN QUERY SELECT
                        false, false, 'invalid_draft_state'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF p_target_doc_version IS NULL OR p_target_doc_version < 1 THEN
                    RETURN QUERY SELECT
                        false, false, 'invalid_document_version'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF v_target_doc_id !~ '^[a-z]{3,4}_[0-7][0-9A-HJKMNP-TV-Z]{25}$' THEN
                    RETURN QUERY SELECT
                        false, false, 'invalid_target_doc_id'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF v_cmd_receipt_id !~ '^(rcp|cmd)_[0-9A-HJKMNP-TV-Z]{26}$' THEN
                    RETURN QUERY SELECT
                        false, false, 'invalid_cmd_receipt_id'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                -- Fail-closed verification of frozen B, O, D, k4, h4 against persisted intent & link.
                IF btrim(v_intent.basis_key_sha256) IS DISTINCT FROM btrim(COALESCE(p_expected_basis_key_sha256, '')) THEN
                    RETURN QUERY SELECT
                        false, false, 'basis_mismatch'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF v_link.tenant_org_id IS DISTINCT FROM btrim(COALESCE(p_expected_tenant_org_id, '')) THEN
                    RETURN QUERY SELECT
                        false, false, 'org_mismatch'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                v_frozen_deal_id := NULLIF(btrim(v_intent.payload_jcs #>> '{document,dealId}'), '');
                IF v_frozen_deal_id IS NULL
                   OR p_expected_deal_id IS NULL
                   OR v_frozen_deal_id IS DISTINCT FROM p_expected_deal_id::text THEN
                    RETURN QUERY SELECT
                        false, false, 'deal_mismatch'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF btrim(v_intent.attempt_key) IS DISTINCT FROM btrim(COALESCE(p_expected_attempt_key, '')) THEN
                    RETURN QUERY SELECT
                        false, false, 'attempt_key_mismatch'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF btrim(v_intent.payload_jcs_sha256) IS DISTINCT FROM btrim(COALESCE(p_expected_body_digest_sha256, '')) THEN
                    RETURN QUERY SELECT
                        false, false, 'body_digest_mismatch'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                -- Isolated / conflict links cannot be finalized without manual resolution (Z293 / Z291).
                IF v_link.link_state IN ('conflict', 'isolated_zero_targets', 'isolated_ambiguous_multiple') THEN
                    RETURN QUERY SELECT
                        false, false, 'link_state_blocked'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                -- Already reconciled: exact replay is idempotent; any different target or receipt is rejected!
                IF v_link.link_state = 'reconciled'
                   OR v_intent.delivery_state IN ('delivered_awaiting_posting', 'posted_confirmed') THEN
                    IF v_link.target_doc_id = v_target_doc_id
                       AND v_link.cmd_receipt_id = v_cmd_receipt_id THEN
                        RETURN QUERY SELECT
                            false, true, 'already_reconciled'::text,
                            v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                            v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                        RETURN;
                    END IF;

                    RETURN QUERY SELECT
                        false, false, 'conflicting_target_for_reconciled_basis'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                -- Current worker ownership checks (S06 / Z289).
                IF v_intent.fence_token IS DISTINCT FROM p_expected_fence_token THEN
                    RETURN QUERY SELECT
                        false, false, 'stale_fence_token'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF char_length(v_worker) = 0 OR v_intent.lease_owner_id IS DISTINCT FROM v_worker THEN
                    RETURN QUERY SELECT
                        false, false, 'owner_mismatch'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                IF v_intent.locked_until IS NULL OR v_intent.locked_until <= p_now THEN
                    RETURN QUERY SELECT
                        false, false, 'lease_expired'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                -- Prevent conflicting target assignment on this or another basis in the same org/system.
                IF v_link.target_doc_id IS NOT NULL AND v_link.target_doc_id IS DISTINCT FROM v_target_doc_id THEN
                    RETURN QUERY SELECT
                        false, false, 'conflicting_target_doc_id'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                SELECT EXISTS (
                    SELECT 1
                      FROM integration.aifina_basis_links_v2 AS b2
                     WHERE b2.account_id = p_account_id
                       AND b2.company_id = p_company_id
                       AND b2.tenant_org_id = v_link.tenant_org_id
                       AND b2.external_system = v_link.external_system
                       AND b2.target_doc_id = v_target_doc_id
                       AND b2.id <> v_link.id
                ) INTO v_other_basis_exists;

                IF v_other_basis_exists THEN
                    RETURN QUERY SELECT
                        false, false, 'target_doc_already_bound_to_other_basis'::text,
                        v_intent.fence_token, v_intent.delivery_state, v_link.link_state,
                        v_link.target_doc_id, v_link.cmd_receipt_id, v_link.target_doc_state, v_link.target_doc_version, v_link.legacy_write_frozen;
                    RETURN;
                END IF;

                -- Atomic single-transaction finalization: link D -> d reconciled + o4 completed
                -- as `delivered_awaiting_posting` (NEVER `posted_confirmed`).
                UPDATE integration.aifina_basis_links_v2 AS b
                   SET link_state = 'reconciled',
                       target_doc_id = v_target_doc_id,
                       cmd_receipt_id = v_cmd_receipt_id,
                       target_doc_state = v_target_doc_state,
                       target_doc_version = p_target_doc_version,
                       receipt_schema_version = '2.0',
                       receipt_reconciled_at = p_now,
                       receipt_source = p_receipt_source,
                       isolation_reason = NULL,
                       legacy_write_frozen = true,
                       updated_at = p_now
                 WHERE b.id = v_link.id
                RETURNING * INTO v_link;

                UPDATE integration.aifina_sync_intents AS s
                   SET delivery_state = 'delivered_awaiting_posting',
                       last_error_code = NULL,
                       delivery_paused_reason = NULL,
                       locked_until = NULL,
                       lease_owner_id = NULL,
                       updated_at = p_now
                 WHERE s.id = v_intent.id
                RETURNING * INTO v_intent;

                RETURN QUERY SELECT
                    true,
                    false,
                    NULL::text,
                    v_intent.fence_token,
                    v_intent.delivery_state,
                    v_link.link_state,
                    v_link.target_doc_id,
                    v_link.cmd_receipt_id,
                    v_link.target_doc_state,
                    v_link.target_doc_version,
                    v_link.legacy_write_frozen;
            END;
            $$;

            -- C51 hardening of C50a `aifina_apply_draft_fenced_outcome_v2` (same N-1 signature):
            -- Forbid `posted_confirmed` for v2 draft creation intents, allow `delivered_awaiting_posting`,
            -- treat `delivered_awaiting_posting` as already completed, and freeze legacy writes on reconcile.
            CREATE OR REPLACE FUNCTION integration.aifina_apply_draft_fenced_outcome_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_intent_id uuid,
                p_worker_id text,
                p_expected_fence_token bigint,
                p_next_delivery_state text,
                p_next_link_state text,
                p_pre_dispatch_aborted boolean,
                p_target_doc_id text,
                p_cmd_receipt_id text,
                p_error_code text,
                p_now timestamptz
            ) RETURNS TABLE (
                applied boolean,
                rejection_reason text,
                current_fence_token bigint,
                current_delivery_state text,
                current_link_state text,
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
                v_intent integration.aifina_sync_intents%ROWTYPE;
                v_link integration.aifina_basis_links_v2%ROWTYPE;
                v_worker text;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_apply_draft_fenced_outcome_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_apply_draft_fenced_outcome_v2'
                        USING ERRCODE = '42501';
                END IF;

                IF p_next_delivery_state NOT IN ('pending', 'uncertain', 'delivered_awaiting_posting', 'discrepancy_flagged') THEN
                    RAISE EXCEPTION 'C51 unsupported next_delivery_state % (posted_confirmed forbidden for draft receipt)',
                        COALESCE(p_next_delivery_state, 'NULL')
                        USING ERRCODE = '22023';
                END IF;

                IF p_next_link_state NOT IN ('ready', 'unknown', 'reconciled', 'conflict') THEN
                    RAISE EXCEPTION 'C51 unsupported next_link_state %', COALESCE(p_next_link_state, 'NULL')
                        USING ERRCODE = '22023';
                END IF;

                v_worker := btrim(COALESCE(p_worker_id, ''));

                SELECT *
                  INTO v_intent
                  FROM integration.aifina_sync_intents AS s
                 WHERE s.id = p_intent_id
                   AND s.account_id = p_account_id
                   AND s.company_id = p_company_id
                   AND s.source_event_type = 'commerce.invoice.create_draft.v2'
                 FOR UPDATE;

                IF NOT FOUND THEN
                    RETURN QUERY SELECT false, 'not_found'::text, NULL::bigint, NULL::text, NULL::text, NULL::text, NULL::text;
                    RETURN;
                END IF;

                SELECT *
                  INTO v_link
                  FROM integration.aifina_basis_links_v2 AS b
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = v_intent.basis_key_sha256
                 FOR UPDATE;

                IF v_intent.delivery_state IN ('delivered_awaiting_posting', 'posted_confirmed')
                   OR v_link.link_state = 'reconciled' THEN
                    RETURN QUERY SELECT
                        false,
                        'already_confirmed'::text,
                        v_intent.fence_token,
                        v_intent.delivery_state,
                        v_link.link_state,
                        v_link.target_doc_id,
                        v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.fence_token IS DISTINCT FROM p_expected_fence_token THEN
                    RETURN QUERY SELECT
                        false,
                        'stale_fence_token'::text,
                        v_intent.fence_token,
                        v_intent.delivery_state,
                        v_link.link_state,
                        v_link.target_doc_id,
                        v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.lease_owner_id IS DISTINCT FROM v_worker THEN
                    RETURN QUERY SELECT
                        false,
                        'owner_mismatch'::text,
                        v_intent.fence_token,
                        v_intent.delivery_state,
                        v_link.link_state,
                        v_link.target_doc_id,
                        v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF v_intent.locked_until IS NULL OR v_intent.locked_until <= p_now THEN
                    RETURN QUERY SELECT
                        false,
                        'lease_expired'::text,
                        v_intent.fence_token,
                        v_intent.delivery_state,
                        v_link.link_state,
                        v_link.target_doc_id,
                        v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                IF p_next_delivery_state = 'pending' AND (v_intent.delivery_state = 'uncertain' OR NOT p_pre_dispatch_aborted) THEN
                    RETURN QUERY SELECT
                        false,
                        'uncertain_cannot_reset_to_pending'::text,
                        v_intent.fence_token,
                        v_intent.delivery_state,
                        v_link.link_state,
                        v_link.target_doc_id,
                        v_link.cmd_receipt_id;
                    RETURN;
                END IF;

                UPDATE integration.aifina_sync_intents AS s
                   SET delivery_state = p_next_delivery_state,
                       last_error_code = p_error_code,
                       delivery_paused_reason = CASE
                           WHEN p_next_delivery_state IN ('pending', 'uncertain') THEN p_error_code
                           ELSE NULL
                       END,
                       locked_until = NULL,
                       lease_owner_id = NULL,
                       updated_at = p_now
                 WHERE s.id = v_intent.id
                RETURNING * INTO v_intent;

                IF v_link.id IS NOT NULL THEN
                    UPDATE integration.aifina_basis_links_v2 AS b
                       SET link_state = p_next_link_state,
                           target_doc_id = COALESCE(b.target_doc_id, p_target_doc_id),
                           cmd_receipt_id = COALESCE(b.cmd_receipt_id, p_cmd_receipt_id),
                           legacy_write_frozen = CASE
                               WHEN p_next_link_state = 'reconciled' THEN true
                               ELSE b.legacy_write_frozen
                           END,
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
                     WHERE b.id = v_link.id
                       AND b.link_state NOT IN (
                           'reconciled',
                           'isolated_zero_targets',
                           'isolated_ambiguous_multiple'
                       )
                    RETURNING * INTO v_link;
                END IF;

                RETURN QUERY SELECT
                    true,
                    NULL::text,
                    v_intent.fence_token,
                    v_intent.delivery_state,
                    COALESCE(v_link.link_state, p_next_link_state),
                    v_link.target_doc_id,
                    v_link.cmd_receipt_id;
            END;
            $$;

            -- C51 hardening of C50b `aifina_authorize_and_claim_draft_retry_v2` (same N-1 signature):
            -- Also treat `delivered_awaiting_posting` as already confirmed so no retry is ever authorized after q4.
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

                IF v_intent.delivery_state IN ('delivered_awaiting_posting', 'posted_confirmed')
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

            REVOKE ALL ON FUNCTION
                integration.aifina_finalize_draft_receipt_v2(uuid, uuid, uuid, text, bigint, text, uuid, text, text, text, text, text, text, text, integer, text, timestamptz),
                integration.aifina_apply_draft_fenced_outcome_v2(uuid, uuid, uuid, text, bigint, text, text, boolean, text, text, text, timestamptz),
                integration.aifina_authorize_and_claim_draft_retry_v2(uuid, uuid, uuid, text, bigint, uuid, text, text, text, boolean, boolean, integer, boolean, timestamptz, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_finalize_draft_receipt_v2(uuid, uuid, uuid, text, bigint, text, uuid, text, text, text, text, text, text, text, integer, text, timestamptz),
                integration.aifina_apply_draft_fenced_outcome_v2(uuid, uuid, uuid, text, bigint, text, text, boolean, text, text, text, timestamptz),
                integration.aifina_authorize_and_claim_draft_retry_v2(uuid, uuid, uuid, text, bigint, uuid, text, text, text, boolean, boolean, integer, boolean, timestamptz, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_finalize_draft_receipt_v2(uuid, uuid, uuid, text, bigint, text, uuid, text, text, text, text, text, text, text, integer, text, timestamptz);
            ALTER TABLE integration.aifina_basis_links_v2
                DROP COLUMN IF EXISTS receipt_source,
                DROP COLUMN IF EXISTS receipt_reconciled_at,
                DROP COLUMN IF EXISTS receipt_schema_version,
                DROP COLUMN IF EXISTS target_doc_version,
                DROP COLUMN IF EXISTS target_doc_state;
            SQL);
    }
};
