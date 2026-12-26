<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C50a — Additive expand migration for fenced v2 draft delivery (`integration.aifina_sync_intents`
 * + `integration.aifina_basis_links_v2`):
 *
 * - Adds `lease_owner_id` and `delivery_paused_reason` to `integration.aifina_sync_intents`.
 * - Adds `integration.aifina_claim_draft_intents_v2` (`FOR UPDATE SKIP LOCKED`, monotonic
 *   `fence_token`, explicit `lease_owner_id` + `locked_until`, and automatic escalation of
 *   expired `in_flight` leases to `delivery_state = 'uncertain'` / `link_state = 'unknown'`
 *   with `requires_reconciliation = true`).
 * - Adds `integration.aifina_apply_draft_fenced_outcome_v2` enforcing `fence_token`,
 *   `lease_owner_id`, active `locked_until > p_now`, and non-reset of `uncertain` without
 *   proven absence (`S01`, `S04`, `S06`, `S07`, `S08`, `S09`).
 *
 * Preserves all v1 and C46 RPCs unchanged for N-1 compatibility.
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
                ADD COLUMN IF NOT EXISTS lease_owner_id text COLLATE "C",
                ADD COLUMN IF NOT EXISTS delivery_paused_reason text COLLATE "C";

            CREATE INDEX IF NOT EXISTS idx_aifina_intents_draft_v2_claim
                ON integration.aifina_sync_intents (account_id, company_id, delivery_state, locked_until, cursor_seq)
                WHERE source_event_type = 'commerce.invoice.create_draft.v2';

            CREATE OR REPLACE FUNCTION integration.aifina_claim_draft_intents_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_worker_id text,
                p_now timestamptz,
                p_lease_until timestamptz,
                p_limit integer
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                operation_id uuid,
                basis_key_sha256 char(64),
                attempt_key char(64),
                payload_jcs jsonb,
                payload_jcs_sha256 char(64),
                snapshot_revision integer,
                leader_mode text,
                delegation_ref text,
                admission_crm_policy_epoch integer,
                admission_aifina_policy_epoch integer,
                admission_mapping_version integer,
                admission_assignment_epoch integer,
                admission_app_seat_epoch integer,
                prior_delivery_state text,
                delivery_state text,
                fence_token bigint,
                lease_owner_id text,
                locked_until timestamptz,
                attempt_count integer,
                cursor_seq bigint,
                requires_reconciliation boolean
            )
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
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_claim_draft_intents_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_claim_draft_intents_v2'
                        USING ERRCODE = '42501';
                END IF;

                IF p_worker_id IS NULL OR char_length(btrim(p_worker_id)) = 0 THEN
                    RAISE EXCEPTION 'C50a worker_id must be non-empty'
                        USING ERRCODE = '22023';
                END IF;

                IF p_lease_until IS NULL OR p_lease_until <= p_now THEN
                    RAISE EXCEPTION 'C50a lease_until must be strictly greater than now'
                        USING ERRCODE = '22023';
                END IF;

                RETURN QUERY
                WITH candidate AS (
                    SELECT
                        s.id,
                        s.delivery_state AS prior_state
                    FROM integration.aifina_sync_intents AS s
                    WHERE s.account_id = p_account_id
                      AND s.company_id = p_company_id
                      AND s.source_event_type = 'commerce.invoice.create_draft.v2'
                      AND (
                          s.delivery_state = 'pending'
                          OR (
                              s.delivery_state IN ('in_flight', 'uncertain')
                              AND (s.locked_until IS NULL OR s.locked_until <= p_now)
                          )
                      )
                    ORDER BY s.cursor_seq ASC
                    LIMIT GREATEST(1, LEAST(100, p_limit))
                    FOR UPDATE SKIP LOCKED
                ),
                claimed AS (
                    UPDATE integration.aifina_sync_intents AS u
                    SET delivery_state = CASE
                            WHEN c.prior_state IN ('in_flight', 'uncertain') THEN 'uncertain'
                            ELSE 'in_flight'
                        END,
                        fence_token = u.fence_token + 1,
                        lease_owner_id = btrim(p_worker_id),
                        locked_until = p_lease_until,
                        attempt_count = u.attempt_count + 1,
                        delivery_paused_reason = NULL,
                        updated_at = p_now
                    FROM candidate AS c
                    WHERE u.id = c.id
                    RETURNING
                        u.id,
                        u.account_id,
                        u.company_id,
                        u.operation_id,
                        u.basis_key_sha256,
                        u.attempt_key,
                        u.payload_jcs,
                        u.payload_jcs_sha256,
                        u.snapshot_revision,
                        u.leader_mode,
                        u.delegation_ref,
                        u.admission_crm_policy_epoch,
                        u.admission_aifina_policy_epoch,
                        u.admission_mapping_version,
                        u.admission_assignment_epoch,
                        u.admission_app_seat_epoch,
                        c.prior_state,
                        u.delivery_state,
                        u.fence_token,
                        u.lease_owner_id,
                        u.locked_until,
                        u.attempt_count,
                        u.cursor_seq,
                        (c.prior_state IN ('in_flight', 'uncertain')) AS requires_reconciliation
                ),
                sync_links AS (
                    UPDATE integration.aifina_basis_links_v2 AS b
                    SET link_state = CASE
                            WHEN cl.requires_reconciliation THEN 'unknown'
                            ELSE 'in_flight'
                        END,
                        updated_at = p_now
                    FROM claimed AS cl
                    WHERE b.account_id = cl.account_id
                      AND b.company_id = cl.company_id
                      AND b.basis_key_sha256 = cl.basis_key_sha256
                      AND b.link_state NOT IN ('reconciled', 'conflict')
                    RETURNING b.id
                )
                SELECT
                    cl.id,
                    cl.account_id,
                    cl.company_id,
                    cl.operation_id,
                    cl.basis_key_sha256,
                    cl.attempt_key,
                    cl.payload_jcs,
                    cl.payload_jcs_sha256,
                    cl.snapshot_revision,
                    cl.leader_mode,
                    cl.delegation_ref,
                    cl.admission_crm_policy_epoch,
                    cl.admission_aifina_policy_epoch,
                    cl.admission_mapping_version,
                    cl.admission_assignment_epoch,
                    cl.admission_app_seat_epoch,
                    cl.prior_state,
                    cl.delivery_state,
                    cl.fence_token,
                    cl.lease_owner_id,
                    cl.locked_until,
                    cl.attempt_count,
                    cl.cursor_seq,
                    cl.requires_reconciliation
                FROM claimed AS cl
                LEFT JOIN (SELECT count(*) AS _synced FROM sync_links) AS _s ON true
                ORDER BY cl.cursor_seq ASC;
            END;
            $$;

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

                IF p_next_delivery_state NOT IN ('pending', 'uncertain', 'posted_confirmed', 'discrepancy_flagged') THEN
                    RAISE EXCEPTION 'C50a unsupported next_delivery_state %', COALESCE(p_next_delivery_state, 'NULL')
                        USING ERRCODE = '22023';
                END IF;

                IF p_next_link_state NOT IN ('ready', 'unknown', 'reconciled', 'conflict') THEN
                    RAISE EXCEPTION 'C50a unsupported next_link_state %', COALESCE(p_next_link_state, 'NULL')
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

                IF v_intent.delivery_state = 'posted_confirmed' OR v_link.link_state = 'reconciled' THEN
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
                       AND b.link_state <> 'reconciled'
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

            REVOKE ALL ON FUNCTION
                integration.aifina_claim_draft_intents_v2(uuid, uuid, text, timestamptz, timestamptz, integer),
                integration.aifina_apply_draft_fenced_outcome_v2(uuid, uuid, uuid, text, bigint, text, text, boolean, text, text, text, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_claim_draft_intents_v2(uuid, uuid, text, timestamptz, timestamptz, integer),
                integration.aifina_apply_draft_fenced_outcome_v2(uuid, uuid, uuid, text, bigint, text, text, boolean, text, text, text, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_apply_draft_fenced_outcome_v2(uuid, uuid, uuid, text, bigint, text, text, boolean, text, text, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_claim_draft_intents_v2(uuid, uuid, text, timestamptz, timestamptz, integer);
            DROP INDEX IF EXISTS integration.idx_aifina_intents_draft_v2_claim;
            ALTER TABLE integration.aifina_sync_intents
                DROP COLUMN IF EXISTS delivery_paused_reason,
                DROP COLUMN IF EXISTS lease_owner_id;
            SQL);
    }
};
