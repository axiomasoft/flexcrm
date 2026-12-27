<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C62c — Additive expand migration for revocation-bound serving, persistent tombstones,
 * cross-build purge (active + staging), measured cleanup latency, and derived-total clearing.
 *
 * Guarantees (`S01`, `S07`, `S08`, `S09`, `Z299`, `Z301`, `Z303`):
 * - Adds `app_grant_epoch`, TTL `expires_at` (`T`), `revocation_state`, `derived_totals_cleared`,
 *   `last_purged_at`, `last_purge_duration_us`, and `last_revocation_event_id` to
 *   `integration.aifina_settlement_projection_builds`.
 * - Adds `integration.aifina_settlement_projection_tombstones` (persistent row-level tombstones
 *   blocking hidden-row resurrection across rebuilds until a strictly newer authz epoch).
 * - Adds `integration.aifina_settlement_projection_revocations` (monotonic scope-level revocation
 *   floor blocking pre-revocation staging builds and stale reads even when webhook delivery is lost).
 * - Both new tables enforce PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` with 4 InitPlan
 *   policies scoped `TO feed_owner, feed_maintenance` and zero direct runtime grants.
 * - Replaces `apply_snapshot_page_v1`, `apply_change_page_v1`, and `publish_build_v1` to enforce
 *   tombstone anti-resurrection, cross-build tombstone purge, monotonic settlement version guard
 *   (`r12` after `r13`), and replaced-build row purging, while adding `v2` / purge / bind RPCs.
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
            ALTER TABLE integration.aifina_settlement_projection_builds
                ADD COLUMN IF NOT EXISTS app_grant_epoch integer NOT NULL DEFAULT 1
                    CHECK (app_grant_epoch >= 1),
                ADD COLUMN IF NOT EXISTS expires_at timestamptz,
                ADD COLUMN IF NOT EXISTS last_purged_at timestamptz,
                ADD COLUMN IF NOT EXISTS last_purge_duration_us integer
                    CHECK (last_purge_duration_us IS NULL OR last_purge_duration_us >= 0),
                ADD COLUMN IF NOT EXISTS last_revocation_event_id text COLLATE "C",
                ADD COLUMN IF NOT EXISTS revocation_state text COLLATE "C" NOT NULL DEFAULT 'active'
                    CHECK (revocation_state IN ('active', 'revoked', 'purged')),
                ADD COLUMN IF NOT EXISTS derived_totals_cleared boolean NOT NULL DEFAULT false;

            CREATE TABLE IF NOT EXISTS integration.aifina_settlement_projection_tombstones (
                id                          uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                  uuid NOT NULL,
                company_id                  uuid NOT NULL,
                org_id                      text COLLATE "C" NOT NULL
                    CHECK (org_id ~ '^org_[0-9A-HJKMNP-TV-Z]{26}$'),
                external_system             text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(external_system)) BETWEEN 1 AND 64),
                role_scope                  text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(role_scope)) BETWEEN 2 AND 64),
                direction_scope             text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(direction_scope)) BETWEEN 1 AND 512),
                row_key                     text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(row_key)) BETWEEN 8 AND 256),
                deal_uuid                   uuid NOT NULL,
                invoice_id                  text COLLATE "C" NOT NULL
                    CHECK (invoice_id ~ '^[a-z]{2,6}_[0-9A-HJKMNP-TV-Z]{26}$'),
                currency                    char(3) COLLATE "C" NOT NULL
                    CHECK (currency ~ '^[A-Z]{3}$'),
                revoked_event_id            text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(revoked_event_id)) BETWEEN 8 AND 128),
                revoked_policy_epoch        integer NOT NULL CHECK (revoked_policy_epoch >= 1),
                revoked_permission_version  integer NOT NULL CHECK (revoked_permission_version >= 1),
                revoked_mapping_version     integer NOT NULL CHECK (revoked_mapping_version >= 1),
                revoked_assignment_epoch    integer NOT NULL CHECK (revoked_assignment_epoch >= 1),
                revoked_app_grant_epoch     integer NOT NULL CHECK (revoked_app_grant_epoch >= 1),
                reason_code                 text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(reason_code)) BETWEEN 1 AND 128),
                revoked_at                  timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, org_id, external_system, role_scope, direction_scope, row_key)
            );

            CREATE INDEX IF NOT EXISTS idx_aifina_proj_tombstones_scope
                ON integration.aifina_settlement_projection_tombstones (
                    account_id, company_id, org_id, external_system, role_scope, direction_scope
                );

            CREATE TABLE IF NOT EXISTS integration.aifina_settlement_projection_revocations (
                account_id                   uuid NOT NULL,
                company_id                   uuid NOT NULL,
                org_id                       text COLLATE "C" NOT NULL
                    CHECK (org_id ~ '^org_[0-9A-HJKMNP-TV-Z]{26}$'),
                external_system              text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(external_system)) BETWEEN 1 AND 64),
                role_scope                   text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(role_scope)) BETWEEN 2 AND 64),
                direction_scope              text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(direction_scope)) BETWEEN 1 AND 512),
                min_valid_policy_epoch       integer NOT NULL DEFAULT 1 CHECK (min_valid_policy_epoch >= 1),
                min_valid_permission_version integer NOT NULL DEFAULT 1 CHECK (min_valid_permission_version >= 1),
                min_valid_mapping_version    integer NOT NULL DEFAULT 1 CHECK (min_valid_mapping_version >= 1),
                min_valid_assignment_epoch   integer NOT NULL DEFAULT 1 CHECK (min_valid_assignment_epoch >= 1),
                min_valid_app_grant_epoch    integer NOT NULL DEFAULT 1 CHECK (min_valid_app_grant_epoch >= 1),
                last_revocation_event_id     text COLLATE "C",
                last_reason_code             text COLLATE "C",
                purged_builds_count          integer NOT NULL DEFAULT 0 CHECK (purged_builds_count >= 0),
                purged_rows_count            integer NOT NULL DEFAULT 0 CHECK (purged_rows_count >= 0),
                last_purge_duration_us       integer CHECK (last_purge_duration_us IS NULL OR last_purge_duration_us >= 0),
                revoked_at                   timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (account_id, company_id, org_id, external_system, role_scope, direction_scope)
            );

            ALTER TABLE integration.aifina_settlement_projection_tombstones ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_settlement_projection_tombstones FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_proj_tomb_sel ON integration.aifina_settlement_projection_tombstones
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_tomb_ins ON integration.aifina_settlement_projection_tombstones
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_proj_tomb_upd ON integration.aifina_settlement_projection_tombstones
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_tomb_del ON integration.aifina_settlement_projection_tombstones
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            ALTER TABLE integration.aifina_settlement_projection_revocations ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_settlement_projection_revocations FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_proj_rev_sel ON integration.aifina_settlement_projection_revocations
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_rev_ins ON integration.aifina_settlement_projection_revocations
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_proj_rev_upd ON integration.aifina_settlement_projection_revocations
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_proj_rev_del ON integration.aifina_settlement_projection_revocations
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE OR REPLACE FUNCTION integration.aifina_projection_bind_build_security_v1(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_app_grant_epoch integer,
                p_expires_at timestamptz,
                p_now timestamptz
            ) RETURNS TABLE (
                build_id uuid,
                app_grant_epoch integer,
                expires_at timestamptz,
                state text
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
                v_rev integration.aifina_settlement_projection_revocations%ROWTYPE;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_bind_build_security_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_bind_build_security_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF p_app_grant_epoch IS NULL OR p_app_grant_epoch < 1 THEN
                    RAISE EXCEPTION 'aifina.subscription.body_conflict: app_grant_epoch must be >= 1'
                        USING ERRCODE = 'P0001';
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
                IF v_build.state <> 'staging' OR v_build.revocation_state <> 'active' THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: cannot bind security on non-active staging build'
                        USING ERRCODE = 'P0001';
                END IF;

                SELECT * INTO v_rev
                FROM integration.aifina_settlement_projection_revocations AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = v_build.org_id
                  AND r.external_system = v_build.external_system
                  AND r.role_scope = v_build.role_scope
                  AND r.direction_scope = v_build.direction_scope;

                IF FOUND AND (
                    v_build.policy_epoch < v_rev.min_valid_policy_epoch
                    OR v_build.permission_version < v_rev.min_valid_permission_version
                    OR v_build.mapping_version < v_rev.min_valid_mapping_version
                    OR v_build.assignment_epoch < v_rev.min_valid_assignment_epoch
                    OR p_app_grant_epoch < v_rev.min_valid_app_grant_epoch
                ) THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build security epochs are below active revocation floor'
                        USING ERRCODE = 'P0001';
                END IF;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET app_grant_epoch = p_app_grant_epoch,
                    expires_at = p_expires_at,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT p_build_id, p_app_grant_epoch, p_expires_at, v_build.state;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_purge_revoked_row_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_org_id text,
                p_external_system text,
                p_role_scope text,
                p_direction_scope text,
                p_row_key text,
                p_deal_uuid uuid,
                p_invoice_id text,
                p_currency char(3),
                p_revoked_event_id text,
                p_policy_epoch integer,
                p_permission_version integer,
                p_mapping_version integer,
                p_assignment_epoch integer,
                p_app_grant_epoch integer,
                p_reason_code text,
                p_now timestamptz
            ) RETURNS TABLE (
                tombstone_id uuid,
                purged_builds integer,
                purged_rows integer,
                purge_duration_us integer
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_started_at timestamptz;
                v_tombstone_id uuid;
                v_purged_builds integer := 0;
                v_purged_rows integer := 0;
                v_duration_us integer := 0;
            BEGIN
                v_started_at := pg_catalog.clock_timestamp();
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_purge_revoked_row_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_purge_revoked_row_v1'
                        USING ERRCODE = '42501';
                END IF;

                INSERT INTO integration.aifina_settlement_projection_tombstones (
                    account_id,
                    company_id,
                    org_id,
                    external_system,
                    role_scope,
                    direction_scope,
                    row_key,
                    deal_uuid,
                    invoice_id,
                    currency,
                    revoked_event_id,
                    revoked_policy_epoch,
                    revoked_permission_version,
                    revoked_mapping_version,
                    revoked_assignment_epoch,
                    revoked_app_grant_epoch,
                    reason_code,
                    revoked_at
                ) VALUES (
                    p_account_id,
                    p_company_id,
                    p_org_id,
                    p_external_system,
                    p_role_scope,
                    p_direction_scope,
                    p_row_key,
                    p_deal_uuid,
                    p_invoice_id,
                    p_currency,
                    p_revoked_event_id,
                    p_policy_epoch,
                    p_permission_version,
                    p_mapping_version,
                    p_assignment_epoch,
                    p_app_grant_epoch,
                    p_reason_code,
                    p_now
                )
                ON CONFLICT (account_id, company_id, org_id, external_system, role_scope, direction_scope, row_key)
                DO UPDATE SET
                    revoked_event_id = EXCLUDED.revoked_event_id,
                    revoked_policy_epoch = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_policy_epoch, EXCLUDED.revoked_policy_epoch),
                    revoked_permission_version = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_permission_version, EXCLUDED.revoked_permission_version),
                    revoked_mapping_version = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_mapping_version, EXCLUDED.revoked_mapping_version),
                    revoked_assignment_epoch = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_assignment_epoch, EXCLUDED.revoked_assignment_epoch),
                    revoked_app_grant_epoch = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_app_grant_epoch, EXCLUDED.revoked_app_grant_epoch),
                    reason_code = EXCLUDED.reason_code,
                    revoked_at = EXCLUDED.revoked_at
                RETURNING id INTO v_tombstone_id;

                -- Lock and purge the revoked row from BOTH active (published) and in-progress (staging) copies.
                WITH target_builds AS (
                    SELECT b.build_id
                    FROM integration.aifina_settlement_projection_builds AS b
                    WHERE b.account_id = p_account_id
                      AND b.company_id = p_company_id
                      AND b.org_id = p_org_id
                      AND b.external_system = p_external_system
                      AND b.role_scope = p_role_scope
                      AND b.direction_scope = p_direction_scope
                      AND b.state IN ('published', 'staging')
                      AND b.policy_epoch <= p_policy_epoch
                      AND b.permission_version <= p_permission_version
                      AND b.assignment_epoch <= p_assignment_epoch
                      AND b.app_grant_epoch <= p_app_grant_epoch
                    FOR UPDATE NOWAIT
                ),
                deleted_rows AS (
                    DELETE FROM integration.aifina_settlement_projection_rows AS r
                    USING target_builds AS tb
                    WHERE r.build_id = tb.build_id
                      AND r.account_id = p_account_id
                      AND r.company_id = p_company_id
                      AND r.row_key = p_row_key
                    RETURNING r.build_id
                ),
                updated_builds AS (
                    UPDATE integration.aifina_settlement_projection_builds AS b
                    SET complete = false,
                        derived_totals_cleared = true,
                        last_revocation_event_id = p_revoked_event_id,
                        last_purged_at = p_now,
                        updated_at = p_now
                    FROM target_builds AS tb
                    WHERE b.build_id = tb.build_id
                    RETURNING b.build_id
                )
                SELECT
                    (SELECT count(*)::integer FROM updated_builds),
                    (SELECT count(*)::integer FROM deleted_rows)
                INTO v_purged_builds, v_purged_rows;

                v_duration_us := GREATEST(
                    0,
                    pg_catalog.floor(EXTRACT(EPOCH FROM (pg_catalog.clock_timestamp() - v_started_at)) * 1000000)::integer
                );

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET last_purge_duration_us = v_duration_us
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.org_id = p_org_id
                  AND b.external_system = p_external_system
                  AND b.role_scope = p_role_scope
                  AND b.direction_scope = p_direction_scope
                  AND b.last_revocation_event_id = p_revoked_event_id;

                RETURN QUERY SELECT v_tombstone_id, v_purged_builds, v_purged_rows, v_duration_us;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_purge_revoked_scope_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_org_id text,
                p_external_system text,
                p_role_scope text,
                p_direction_scope text,
                p_min_policy_epoch integer,
                p_min_permission_version integer,
                p_min_mapping_version integer,
                p_min_assignment_epoch integer,
                p_min_app_grant_epoch integer,
                p_revocation_event_id text,
                p_reason_code text,
                p_now timestamptz
            ) RETURNS TABLE (
                purged_builds integer,
                purged_rows integer,
                purge_duration_us integer,
                min_valid_policy_epoch integer,
                min_valid_app_grant_epoch integer
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_started_at timestamptz;
                v_purged_builds integer := 0;
                v_purged_rows integer := 0;
                v_duration_us integer := 0;
                v_eff_policy integer;
                v_eff_perm integer;
                v_eff_map integer;
                v_eff_assign integer;
                v_eff_grant integer;
            BEGIN
                v_started_at := pg_catalog.clock_timestamp();
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_purge_revoked_scope_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_purge_revoked_scope_v1'
                        USING ERRCODE = '42501';
                END IF;

                INSERT INTO integration.aifina_settlement_projection_revocations (
                    account_id,
                    company_id,
                    org_id,
                    external_system,
                    role_scope,
                    direction_scope,
                    min_valid_policy_epoch,
                    min_valid_permission_version,
                    min_valid_mapping_version,
                    min_valid_assignment_epoch,
                    min_valid_app_grant_epoch,
                    last_revocation_event_id,
                    last_reason_code,
                    revoked_at
                ) VALUES (
                    p_account_id,
                    p_company_id,
                    p_org_id,
                    p_external_system,
                    p_role_scope,
                    p_direction_scope,
                    p_min_policy_epoch,
                    p_min_permission_version,
                    p_min_mapping_version,
                    p_min_assignment_epoch,
                    p_min_app_grant_epoch,
                    p_revocation_event_id,
                    p_reason_code,
                    p_now
                )
                ON CONFLICT (account_id, company_id, org_id, external_system, role_scope, direction_scope)
                DO UPDATE SET
                    min_valid_policy_epoch = GREATEST(integration.aifina_settlement_projection_revocations.min_valid_policy_epoch, EXCLUDED.min_valid_policy_epoch),
                    min_valid_permission_version = GREATEST(integration.aifina_settlement_projection_revocations.min_valid_permission_version, EXCLUDED.min_valid_permission_version),
                    min_valid_mapping_version = GREATEST(integration.aifina_settlement_projection_revocations.min_valid_mapping_version, EXCLUDED.min_valid_mapping_version),
                    min_valid_assignment_epoch = GREATEST(integration.aifina_settlement_projection_revocations.min_valid_assignment_epoch, EXCLUDED.min_valid_assignment_epoch),
                    min_valid_app_grant_epoch = GREATEST(integration.aifina_settlement_projection_revocations.min_valid_app_grant_epoch, EXCLUDED.min_valid_app_grant_epoch),
                    last_revocation_event_id = EXCLUDED.last_revocation_event_id,
                    last_reason_code = EXCLUDED.last_reason_code,
                    revoked_at = EXCLUDED.revoked_at
                RETURNING
                    min_valid_policy_epoch,
                    min_valid_permission_version,
                    min_valid_mapping_version,
                    min_valid_assignment_epoch,
                    min_valid_app_grant_epoch
                INTO v_eff_policy, v_eff_perm, v_eff_map, v_eff_assign, v_eff_grant;

                WITH target_builds AS (
                    SELECT b.build_id
                    FROM integration.aifina_settlement_projection_builds AS b
                    WHERE b.account_id = p_account_id
                      AND b.company_id = p_company_id
                      AND b.org_id = p_org_id
                      AND b.external_system = p_external_system
                      AND b.role_scope = p_role_scope
                      AND b.direction_scope = p_direction_scope
                      AND b.state IN ('published', 'staging')
                      AND (
                          b.policy_epoch < v_eff_policy
                          OR b.permission_version < v_eff_perm
                          OR b.mapping_version < v_eff_map
                          OR b.assignment_epoch < v_eff_assign
                          OR b.app_grant_epoch < v_eff_grant
                      )
                    FOR UPDATE NOWAIT
                ),
                deleted_rows AS (
                    DELETE FROM integration.aifina_settlement_projection_rows AS r
                    USING target_builds AS tb
                    WHERE r.build_id = tb.build_id
                      AND r.account_id = p_account_id
                      AND r.company_id = p_company_id
                    RETURNING r.build_id
                ),
                updated_builds AS (
                    UPDATE integration.aifina_settlement_projection_builds AS b
                    SET state = 'withdrawn',
                        revocation_state = 'purged',
                        complete = false,
                        cursor_stopped = true,
                        derived_totals_cleared = true,
                        last_problem_code = p_reason_code,
                        withdrawn_reason = p_reason_code,
                        last_revocation_event_id = p_revocation_event_id,
                        last_purged_at = p_now,
                        updated_at = p_now
                    FROM target_builds AS tb
                    WHERE b.build_id = tb.build_id
                    RETURNING b.build_id
                )
                SELECT
                    (SELECT count(*)::integer FROM updated_builds),
                    (SELECT count(*)::integer FROM deleted_rows)
                INTO v_purged_builds, v_purged_rows;

                v_duration_us := GREATEST(
                    0,
                    pg_catalog.floor(EXTRACT(EPOCH FROM (pg_catalog.clock_timestamp() - v_started_at)) * 1000000)::integer
                );

                UPDATE integration.aifina_settlement_projection_revocations AS r
                SET purged_builds_count = r.purged_builds_count + v_purged_builds,
                    purged_rows_count = r.purged_rows_count + v_purged_rows,
                    last_purge_duration_us = v_duration_us
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = p_org_id
                  AND r.external_system = p_external_system
                  AND r.role_scope = p_role_scope
                  AND r.direction_scope = p_direction_scope;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET last_purge_duration_us = v_duration_us
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.org_id = p_org_id
                  AND b.external_system = p_external_system
                  AND b.role_scope = p_role_scope
                  AND b.direction_scope = p_direction_scope
                  AND b.last_revocation_event_id = p_revocation_event_id;

                RETURN QUERY SELECT v_purged_builds, v_purged_rows, v_duration_us, v_eff_policy, v_eff_grant;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_projection_check_revocation_state_v1(
                p_account_id uuid,
                p_company_id uuid,
                p_org_id text,
                p_external_system text,
                p_role_scope text,
                p_direction_scope text
            ) RETURNS TABLE (
                min_valid_policy_epoch integer,
                min_valid_permission_version integer,
                min_valid_mapping_version integer,
                min_valid_assignment_epoch integer,
                min_valid_app_grant_epoch integer,
                last_revocation_event_id text,
                last_purge_duration_us integer,
                tombstones_json jsonb
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_rev integration.aifina_settlement_projection_revocations%ROWTYPE;
                v_tombstones jsonb := '[]'::jsonb;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_check_revocation_state_v1'
                        USING ERRCODE = '42501';
                END IF;

                SELECT COALESCE(
                    pg_catalog.jsonb_agg(
                        pg_catalog.jsonb_build_object(
                            'rowKey', t.row_key,
                            'dealUuid', t.deal_uuid::text,
                            'invoiceId', t.invoice_id,
                            'currency', btrim(t.currency),
                            'revokedEventId', t.revoked_event_id,
                            'revokedPolicyEpoch', t.revoked_policy_epoch,
                            'revokedPermissionVersion', t.revoked_permission_version,
                            'revokedMappingVersion', t.revoked_mapping_version,
                            'revokedAssignmentEpoch', t.revoked_assignment_epoch,
                            'revokedAppGrantEpoch', t.revoked_app_grant_epoch,
                            'reasonCode', t.reason_code
                        )
                        ORDER BY t.row_key ASC
                    ),
                    '[]'::jsonb
                ) INTO v_tombstones
                FROM integration.aifina_settlement_projection_tombstones AS t
                WHERE t.account_id = p_account_id
                  AND t.company_id = p_company_id
                  AND t.org_id = p_org_id
                  AND t.external_system = p_external_system
                  AND t.role_scope = p_role_scope
                  AND t.direction_scope = p_direction_scope;

                SELECT * INTO v_rev
                FROM integration.aifina_settlement_projection_revocations AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = p_org_id
                  AND r.external_system = p_external_system
                  AND r.role_scope = p_role_scope
                  AND r.direction_scope = p_direction_scope;

                RETURN QUERY SELECT
                    COALESCE(v_rev.min_valid_policy_epoch, 1),
                    COALESCE(v_rev.min_valid_permission_version, 1),
                    COALESCE(v_rev.min_valid_mapping_version, 1),
                    COALESCE(v_rev.min_valid_assignment_epoch, 1),
                    COALESCE(v_rev.min_valid_app_grant_epoch, 1),
                    v_rev.last_revocation_event_id,
                    v_rev.last_purge_duration_us,
                    v_tombstones;
            END;
            $$;

            -- Upgrade snapshot apply v1 in-place: blocks expired builds, revoked builds,
            -- out-of-order settlement version downgrade (r12 after r13), and tombstone resurrection.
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
                v_rev integration.aifina_settlement_projection_revocations%ROWTYPE;
                v_row jsonb;
                v_applied integer := 0;
                v_existing_currency char(3);
                v_row_currency char(3);
                v_deal_uuid uuid;
                v_invoice_id text;
                v_row_key text;
                v_existing_ver_num bigint;
                v_incoming_ver_num bigint;
                v_active_ver text;
                v_tomb_exists boolean;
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
                IF v_build.state NOT IN ('staging') OR v_build.revocation_state <> 'active' THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: snapshot page requires active staging build'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build cursor is stopped'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.expires_at IS NOT NULL AND p_now >= v_build.expires_at THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: projection build TTL expired'
                        USING ERRCODE = 'P0001';
                END IF;

                SELECT * INTO v_rev
                FROM integration.aifina_settlement_projection_revocations AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = v_build.org_id
                  AND r.external_system = v_build.external_system
                  AND r.role_scope = v_build.role_scope
                  AND r.direction_scope = v_build.direction_scope;

                IF FOUND AND (
                    v_build.policy_epoch < v_rev.min_valid_policy_epoch
                    OR v_build.permission_version < v_rev.min_valid_permission_version
                    OR v_build.mapping_version < v_rev.min_valid_mapping_version
                    OR v_build.assignment_epoch < v_rev.min_valid_assignment_epoch
                    OR v_build.app_grant_epoch < v_rev.min_valid_app_grant_epoch
                ) THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build superseded by revocation'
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

                -- Guard against late out-of-order snapshot downgrade (e.g. r12 after r13, Z299)
                v_incoming_ver_num := substring(p_settlement_version FROM 2)::bigint;
                IF v_build.settlement_version IS NOT NULL THEN
                    v_existing_ver_num := substring(v_build.settlement_version FROM 2)::bigint;
                    IF v_incoming_ver_num < v_existing_ver_num THEN
                        RAISE EXCEPTION 'aifina.subscription.stale_cursor: stale snapshot % rejected after %', p_settlement_version, v_build.settlement_version
                            USING ERRCODE = 'P0001';
                    END IF;
                END IF;

                SELECT b2.settlement_version INTO v_active_ver
                FROM integration.aifina_settlement_projection_builds AS b2
                WHERE b2.account_id = p_account_id
                  AND b2.company_id = p_company_id
                  AND b2.org_id = v_build.org_id
                  AND b2.external_system = v_build.external_system
                  AND b2.role_scope = v_build.role_scope
                  AND b2.direction_scope = v_build.direction_scope
                  AND b2.state = 'published'
                  AND b2.revocation_state = 'active'
                  AND b2.policy_epoch = v_build.policy_epoch
                  AND b2.permission_version = v_build.permission_version
                  AND b2.assignment_epoch = v_build.assignment_epoch
                  AND b2.app_grant_epoch = v_build.app_grant_epoch
                  AND b2.build_id <> p_build_id
                LIMIT 1;

                IF v_active_ver IS NOT NULL AND v_incoming_ver_num < substring(v_active_ver FROM 2)::bigint THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: stale snapshot % rejected after published %', p_settlement_version, v_active_ver
                        USING ERRCODE = 'P0001';
                END IF;

                FOR v_row IN SELECT * FROM pg_catalog.jsonb_array_elements(COALESCE(p_rows, '[]'::jsonb))
                LOOP
                    v_deal_uuid := (v_row->>'dealUuid')::uuid;
                    v_invoice_id := v_row->>'invoiceId';
                    v_row_currency := (v_row->>'currency')::char(3);
                    v_row_key := v_row->>'rowKey';

                    -- Persistent tombstone anti-resurrection guard (C62c)
                    SELECT EXISTS (
                        SELECT 1
                        FROM integration.aifina_settlement_projection_tombstones AS t
                        WHERE t.account_id = p_account_id
                          AND t.company_id = p_company_id
                          AND t.org_id = v_build.org_id
                          AND t.external_system = v_build.external_system
                          AND t.role_scope = v_build.role_scope
                          AND t.direction_scope = v_build.direction_scope
                          AND t.row_key = v_row_key
                          AND v_build.policy_epoch <= t.revoked_policy_epoch
                          AND v_build.permission_version <= t.revoked_permission_version
                          AND v_build.assignment_epoch <= t.revoked_assignment_epoch
                          AND v_build.app_grant_epoch <= t.revoked_app_grant_epoch
                    ) INTO v_tomb_exists;

                    IF v_tomb_exists THEN
                        RAISE EXCEPTION 'aifina.subscription.reconciliation_required: revoked row % cannot resurrect on rebuild', v_row_key
                            USING ERRCODE = 'P0001';
                    END IF;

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

            -- Upgrade change apply v1 in-place: persists tombstones, purges revoked rows from
            -- ALL active (published) & staging builds, clears derived totals, and blocks UPSERT resurrection.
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
                v_started_at timestamptz;
                v_build integration.aifina_settlement_projection_builds%ROWTYPE;
                v_rev integration.aifina_settlement_projection_revocations%ROWTYPE;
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
                v_cross_deleted integer := 0;
                v_complete boolean;
                v_saw_tombstone boolean := false;
                v_tomb_exists boolean;
                v_duration_us integer;
            BEGIN
                v_started_at := pg_catalog.clock_timestamp();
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
                IF v_build.state NOT IN ('staging', 'published') OR v_build.revocation_state <> 'active' THEN
                    RAISE EXCEPTION 'aifina.subscription.inactive: build is not active for change application'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build cursor is stopped'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.expires_at IS NOT NULL AND p_now >= v_build.expires_at THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: projection build TTL expired'
                        USING ERRCODE = 'P0001';
                END IF;

                SELECT * INTO v_rev
                FROM integration.aifina_settlement_projection_revocations AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = v_build.org_id
                  AND r.external_system = v_build.external_system
                  AND r.role_scope = v_build.role_scope
                  AND r.direction_scope = v_build.direction_scope;

                IF FOUND AND (
                    v_build.policy_epoch < v_rev.min_valid_policy_epoch
                    OR v_build.permission_version < v_rev.min_valid_permission_version
                    OR v_build.mapping_version < v_rev.min_valid_mapping_version
                    OR v_build.assignment_epoch < v_rev.min_valid_assignment_epoch
                    OR v_build.app_grant_epoch < v_rev.min_valid_app_grant_epoch
                ) THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build superseded by revocation'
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

                    IF v_op_kind = 'RESET_REQUIRED' THEN
                        RAISE EXCEPTION 'aifina.subscription.stale_cursor: RESET_REQUIRED received for event %', v_event_id
                            USING ERRCODE = 'P0001';
                    ELSIF v_op_kind = 'UPSERT' THEN
                        IF v_row IS NULL OR jsonb_typeof(v_row) <> 'object' THEN
                            RAISE EXCEPTION 'aifina.subscription.body_conflict: UPSERT event % missing row object', v_event_id
                                USING ERRCODE = 'P0001';
                        END IF;

                        -- Tombstone anti-resurrection guard (C62c)
                        SELECT EXISTS (
                            SELECT 1
                            FROM integration.aifina_settlement_projection_tombstones AS t
                            WHERE t.account_id = p_account_id
                              AND t.company_id = p_company_id
                              AND t.org_id = v_build.org_id
                              AND t.external_system = v_build.external_system
                              AND t.role_scope = v_build.role_scope
                              AND t.direction_scope = v_build.direction_scope
                              AND t.row_key = v_row_key
                              AND v_build.policy_epoch <= t.revoked_policy_epoch
                              AND v_build.permission_version <= t.revoked_permission_version
                              AND v_build.assignment_epoch <= t.revoked_assignment_epoch
                              AND v_build.app_grant_epoch <= t.revoked_app_grant_epoch
                        ) INTO v_tomb_exists;

                        IF v_tomb_exists THEN
                            RAISE EXCEPTION 'aifina.subscription.reconciliation_required: revoked row % cannot resurrect via UPSERT', v_row_key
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
                    ELSIF v_op_kind = 'DELETE' THEN
                        DELETE FROM integration.aifina_settlement_projection_rows AS r
                        WHERE r.account_id = p_account_id
                          AND r.company_id = p_company_id
                          AND r.build_id = p_build_id
                          AND r.row_key = v_row_key;

                        v_deleted := v_deleted + 1;
                    ELSIF v_op_kind = 'TOMBSTONE_ACCESS_REVOKED' THEN
                        INSERT INTO integration.aifina_settlement_projection_tombstones (
                            account_id,
                            company_id,
                            org_id,
                            external_system,
                            role_scope,
                            direction_scope,
                            row_key,
                            deal_uuid,
                            invoice_id,
                            currency,
                            revoked_event_id,
                            revoked_policy_epoch,
                            revoked_permission_version,
                            revoked_mapping_version,
                            revoked_assignment_epoch,
                            revoked_app_grant_epoch,
                            reason_code,
                            revoked_at
                        ) VALUES (
                            p_account_id,
                            p_company_id,
                            v_build.org_id,
                            v_build.external_system,
                            v_build.role_scope,
                            v_build.direction_scope,
                            v_row_key,
                            v_deal_uuid,
                            v_invoice_id,
                            v_currency,
                            v_event_id,
                            v_build.policy_epoch,
                            v_build.permission_version,
                            v_build.mapping_version,
                            v_build.assignment_epoch,
                            v_build.app_grant_epoch,
                            'TOMBSTONE_ACCESS_REVOKED',
                            p_now
                        )
                        ON CONFLICT (account_id, company_id, org_id, external_system, role_scope, direction_scope, row_key)
                        DO UPDATE SET
                            revoked_event_id = EXCLUDED.revoked_event_id,
                            revoked_policy_epoch = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_policy_epoch, EXCLUDED.revoked_policy_epoch),
                            revoked_permission_version = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_permission_version, EXCLUDED.revoked_permission_version),
                            revoked_mapping_version = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_mapping_version, EXCLUDED.revoked_mapping_version),
                            revoked_assignment_epoch = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_assignment_epoch, EXCLUDED.revoked_assignment_epoch),
                            revoked_app_grant_epoch = GREATEST(integration.aifina_settlement_projection_tombstones.revoked_app_grant_epoch, EXCLUDED.revoked_app_grant_epoch),
                            reason_code = EXCLUDED.reason_code,
                            revoked_at = EXCLUDED.revoked_at;

                        -- Delete from current build AND any other published/staging build in the same scope
                        DELETE FROM integration.aifina_settlement_projection_rows AS r
                        WHERE r.account_id = p_account_id
                          AND r.company_id = p_company_id
                          AND r.build_id = p_build_id
                          AND r.row_key = v_row_key;
                        GET DIAGNOSTICS v_cross_deleted = ROW_COUNT;
                        v_deleted := v_deleted + v_cross_deleted;

                        WITH sibling_builds AS (
                            SELECT b2.build_id
                            FROM integration.aifina_settlement_projection_builds AS b2
                            WHERE b2.account_id = p_account_id
                              AND b2.company_id = p_company_id
                              AND b2.org_id = v_build.org_id
                              AND b2.external_system = v_build.external_system
                              AND b2.role_scope = v_build.role_scope
                              AND b2.direction_scope = v_build.direction_scope
                              AND b2.state IN ('published', 'staging')
                              AND b2.build_id <> p_build_id
                              AND b2.policy_epoch <= v_build.policy_epoch
                              AND b2.permission_version <= v_build.permission_version
                              AND b2.assignment_epoch <= v_build.assignment_epoch
                              AND b2.app_grant_epoch <= v_build.app_grant_epoch
                        ),
                        purged_sibling_rows AS (
                            DELETE FROM integration.aifina_settlement_projection_rows AS r
                            USING sibling_builds AS sb
                            WHERE r.build_id = sb.build_id
                              AND r.account_id = p_account_id
                              AND r.company_id = p_company_id
                              AND r.row_key = v_row_key
                            RETURNING r.build_id
                        )
                        UPDATE integration.aifina_settlement_projection_builds AS b2
                        SET complete = false,
                            derived_totals_cleared = true,
                            last_revocation_event_id = v_event_id,
                            last_purged_at = p_now,
                            updated_at = p_now
                        FROM sibling_builds AS sb
                        WHERE b2.build_id = sb.build_id;

                        v_saw_tombstone := true;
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

                v_duration_us := CASE
                    WHEN v_saw_tombstone THEN GREATEST(
                        0,
                        pg_catalog.floor(EXTRACT(EPOCH FROM (pg_catalog.clock_timestamp() - v_started_at)) * 1000000)::integer
                    )
                    ELSE NULL
                END;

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
                    derived_totals_cleared = CASE
                        WHEN v_saw_tombstone THEN true
                        WHEN v_applied = 0 AND v_deleted = 0 AND v_replayed > 0 THEN b.derived_totals_cleared
                        ELSE NOT v_complete
                    END,
                    last_purged_at = CASE WHEN v_saw_tombstone THEN p_now ELSE b.last_purged_at END,
                    last_purge_duration_us = COALESCE(v_duration_us, b.last_purge_duration_us),
                    last_revocation_event_id = CASE WHEN v_saw_tombstone THEN v_last_event_id ELSE b.last_revocation_event_id END,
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

            -- Upgrade publish_build_v1 in-place: checks revocation floor, tombstones, TTL T,
            -- and purges replaced published build's rows on atomic swap.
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
                v_rev integration.aifina_settlement_projection_revocations%ROWTYPE;
                v_resurrected integer := 0;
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
                IF v_build.state <> 'staging' OR NOT v_build.complete OR v_build.cursor_stopped OR v_build.revocation_state <> 'active' THEN
                    RAISE EXCEPTION 'aifina.subscription.reconciliation_required: only active complete staging build may be published'
                        USING ERRCODE = 'P0001';
                END IF;
                IF v_build.expires_at IS NOT NULL AND p_now >= v_build.expires_at THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: cannot publish expired projection build'
                        USING ERRCODE = 'P0001';
                END IF;

                SELECT * INTO v_rev
                FROM integration.aifina_settlement_projection_revocations AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = v_build.org_id
                  AND r.external_system = v_build.external_system
                  AND r.role_scope = v_build.role_scope
                  AND r.direction_scope = v_build.direction_scope;

                IF FOUND AND (
                    v_build.policy_epoch < v_rev.min_valid_policy_epoch
                    OR v_build.permission_version < v_rev.min_valid_permission_version
                    OR v_build.mapping_version < v_rev.min_valid_mapping_version
                    OR v_build.assignment_epoch < v_rev.min_valid_assignment_epoch
                    OR v_build.app_grant_epoch < v_rev.min_valid_app_grant_epoch
                ) THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: staging build invalidated by revocation before switchover'
                        USING ERRCODE = 'P0001';
                END IF;

                SELECT count(*)::integer INTO v_resurrected
                FROM integration.aifina_settlement_projection_rows AS r
                JOIN integration.aifina_settlement_projection_tombstones AS t
                  ON t.account_id = r.account_id
                 AND t.company_id = r.company_id
                 AND t.org_id = v_build.org_id
                 AND t.external_system = v_build.external_system
                 AND t.role_scope = v_build.role_scope
                 AND t.direction_scope = v_build.direction_scope
                 AND t.row_key = r.row_key
                WHERE r.build_id = p_build_id
                  AND r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND v_build.policy_epoch <= t.revoked_policy_epoch
                  AND v_build.permission_version <= t.revoked_permission_version
                  AND v_build.assignment_epoch <= t.revoked_assignment_epoch
                  AND v_build.app_grant_epoch <= t.revoked_app_grant_epoch;

                IF v_resurrected > 0 THEN
                    RAISE EXCEPTION 'aifina.subscription.reconciliation_required: staging build contains % revoked row(s)', v_resurrected
                        USING ERRCODE = 'P0001';
                END IF;

                -- Purge rows of replaced published builds during atomic swap (zero lingering copies)
                WITH old_published AS (
                    SELECT old_b.build_id
                    FROM integration.aifina_settlement_projection_builds AS old_b
                    WHERE old_b.account_id = p_account_id
                      AND old_b.company_id = p_company_id
                      AND old_b.org_id = v_build.org_id
                      AND old_b.external_system = v_build.external_system
                      AND old_b.role_scope = v_build.role_scope
                      AND old_b.direction_scope = v_build.direction_scope
                      AND old_b.state = 'published'
                      AND old_b.build_id <> p_build_id
                    FOR UPDATE NOWAIT
                ),
                deleted_old_rows AS (
                    DELETE FROM integration.aifina_settlement_projection_rows AS r
                    USING old_published AS op
                    WHERE r.build_id = op.build_id
                      AND r.account_id = p_account_id
                      AND r.company_id = p_company_id
                    RETURNING r.build_id
                )
                UPDATE integration.aifina_settlement_projection_builds AS old_b
                SET state = 'withdrawn',
                    revocation_state = 'purged',
                    complete = false,
                    derived_totals_cleared = true,
                    withdrawn_reason = 'replaced_by_verified_build',
                    last_purged_at = p_now,
                    updated_at = p_now
                FROM old_published AS op
                WHERE old_b.build_id = op.build_id;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET state = 'published',
                    derived_totals_cleared = false,
                    parity_verified_at = p_now,
                    published_at = p_now,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT p_build_id, 'published'::text;
            END;
            $$;

            -- Strict publish v2: additionally validates live epochs, mappingVersion, appGrantEpoch,
            -- source/consumer generations, and TTL T before atomic switchover.
            CREATE OR REPLACE FUNCTION integration.aifina_projection_publish_build_v2(
                p_build_id uuid,
                p_account_id uuid,
                p_company_id uuid,
                p_live_policy_epoch integer,
                p_live_permission_version integer,
                p_live_mapping_version integer,
                p_live_assignment_epoch integer,
                p_live_app_grant_epoch integer,
                p_source_origin_lineage_id text,
                p_source_lineage_id text,
                p_source_db_writer_epoch integer,
                p_consumer_restore_generation integer,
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
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_publish_build_v2'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company binding mismatch on integration.aifina_projection_publish_build_v2'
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

                IF v_build.policy_epoch IS DISTINCT FROM p_live_policy_epoch
                    OR v_build.permission_version IS DISTINCT FROM p_live_permission_version
                    OR v_build.mapping_version IS DISTINCT FROM p_live_mapping_version
                    OR v_build.assignment_epoch IS DISTINCT FROM p_live_assignment_epoch
                    OR v_build.app_grant_epoch IS DISTINCT FROM p_live_app_grant_epoch
                THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: live authz/grant/mapping/assignment epoch changed before switchover'
                        USING ERRCODE = 'P0001';
                END IF;

                IF v_build.source_origin_lineage_id IS DISTINCT FROM p_source_origin_lineage_id
                    OR v_build.source_lineage_id IS DISTINCT FROM p_source_lineage_id
                    OR v_build.source_db_writer_epoch IS DISTINCT FROM p_source_db_writer_epoch
                    OR v_build.consumer_restore_generation IS DISTINCT FROM p_consumer_restore_generation
                THEN
                    RAISE EXCEPTION 'aifina.subscription.generation_mismatch: live source or consumer generation changed before switchover'
                        USING ERRCODE = 'P0001';
                END IF;

                RETURN QUERY
                SELECT * FROM integration.aifina_projection_publish_build_v1(p_build_id, p_account_id, p_company_id, p_now);
            END;
            $$;

            -- Strict read v2: enforces ALL 10 live bindings (mapping, assignment, appGrantEpoch,
            -- source/consumer generations), revocation floor, TTL T, and tombstone defense-in-depth.
            CREATE OR REPLACE FUNCTION integration.aifina_projection_read_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_org_id text,
                p_external_system text,
                p_role_scope text,
                p_direction_scope text,
                p_policy_epoch integer,
                p_permission_version integer,
                p_mapping_version integer,
                p_assignment_epoch integer,
                p_app_grant_epoch integer,
                p_source_origin_lineage_id text,
                p_source_lineage_id text,
                p_source_db_writer_epoch integer,
                p_consumer_restore_generation integer,
                p_now timestamptz
            ) RETURNS TABLE (
                build_id uuid,
                state text,
                complete boolean,
                settlement_version text,
                source_time_utc timestamptz,
                staleness_seconds bigint,
                expires_at timestamptz,
                expired boolean,
                policy_epoch integer,
                permission_version integer,
                mapping_version integer,
                assignment_epoch integer,
                app_grant_epoch integer,
                last_event_id text,
                last_cursor text,
                last_purge_duration_us integer,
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
                v_rev integration.aifina_settlement_projection_revocations%ROWTYPE;
                v_rows jsonb := '[]'::jsonb;
                v_tomb_hit integer := 0;
                v_expired boolean := false;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_projection_read_v2'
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
                  AND b.revocation_state = 'active'
                LIMIT 1;

                IF NOT FOUND THEN
                    RETURN;
                END IF;

                -- Exact binding check across all epochs, versions, assignment, grant, and both generations
                IF v_build.policy_epoch IS DISTINCT FROM p_policy_epoch
                    OR v_build.permission_version IS DISTINCT FROM p_permission_version
                    OR v_build.mapping_version IS DISTINCT FROM p_mapping_version
                    OR v_build.assignment_epoch IS DISTINCT FROM p_assignment_epoch
                    OR v_build.app_grant_epoch IS DISTINCT FROM p_app_grant_epoch
                    OR v_build.source_origin_lineage_id IS DISTINCT FROM p_source_origin_lineage_id
                    OR v_build.source_lineage_id IS DISTINCT FROM p_source_lineage_id
                    OR v_build.source_db_writer_epoch IS DISTINCT FROM p_source_db_writer_epoch
                    OR v_build.consumer_restore_generation IS DISTINCT FROM p_consumer_restore_generation
                THEN
                    RETURN;
                END IF;

                SELECT * INTO v_rev
                FROM integration.aifina_settlement_projection_revocations AS r
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.org_id = p_org_id
                  AND r.external_system = p_external_system
                  AND r.role_scope = p_role_scope
                  AND r.direction_scope = p_direction_scope;

                IF FOUND AND (
                    v_build.policy_epoch < v_rev.min_valid_policy_epoch
                    OR v_build.permission_version < v_rev.min_valid_permission_version
                    OR v_build.mapping_version < v_rev.min_valid_mapping_version
                    OR v_build.assignment_epoch < v_rev.min_valid_assignment_epoch
                    OR v_build.app_grant_epoch < v_rev.min_valid_app_grant_epoch
                ) THEN
                    RETURN;
                END IF;

                v_expired := (v_build.expires_at IS NOT NULL AND p_now >= v_build.expires_at);
                IF v_expired THEN
                    RETURN QUERY SELECT
                        v_build.build_id,
                        v_build.state,
                        false,
                        NULL::text,
                        v_build.source_time_utc,
                        CASE
                            WHEN v_build.source_time_utc IS NULL THEN NULL
                            ELSE GREATEST(0, pg_catalog.floor(EXTRACT(EPOCH FROM (p_now - v_build.source_time_utc)))::bigint)
                        END,
                        v_build.expires_at,
                        true,
                        v_build.policy_epoch,
                        v_build.permission_version,
                        v_build.mapping_version,
                        v_build.assignment_epoch,
                        v_build.app_grant_epoch,
                        v_build.last_event_id,
                        v_build.last_cursor,
                        v_build.last_purge_duration_us,
                        'projection_ttl_expired'::text,
                        '[]'::jsonb;
                    RETURN;
                END IF;

                SELECT count(*)::integer INTO v_tomb_hit
                FROM integration.aifina_settlement_projection_rows AS r
                JOIN integration.aifina_settlement_projection_tombstones AS t
                  ON t.account_id = r.account_id
                 AND t.company_id = r.company_id
                 AND t.org_id = v_build.org_id
                 AND t.external_system = v_build.external_system
                 AND t.role_scope = v_build.role_scope
                 AND t.direction_scope = v_build.direction_scope
                 AND t.row_key = r.row_key
                WHERE r.account_id = p_account_id
                  AND r.company_id = p_company_id
                  AND r.build_id = v_build.build_id
                  AND v_build.policy_epoch <= t.revoked_policy_epoch
                  AND v_build.permission_version <= t.revoked_permission_version
                  AND v_build.assignment_epoch <= t.revoked_assignment_epoch
                  AND v_build.app_grant_epoch <= t.revoked_app_grant_epoch;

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
                  AND r.build_id = v_build.build_id
                  AND NOT EXISTS (
                      SELECT 1
                      FROM integration.aifina_settlement_projection_tombstones AS t
                      WHERE t.account_id = r.account_id
                        AND t.company_id = r.company_id
                        AND t.org_id = v_build.org_id
                        AND t.external_system = v_build.external_system
                        AND t.role_scope = v_build.role_scope
                        AND t.direction_scope = v_build.direction_scope
                        AND t.row_key = r.row_key
                        AND v_build.policy_epoch <= t.revoked_policy_epoch
                        AND v_build.permission_version <= t.revoked_permission_version
                        AND v_build.assignment_epoch <= t.revoked_assignment_epoch
                        AND v_build.app_grant_epoch <= t.revoked_app_grant_epoch
                  );

                RETURN QUERY SELECT
                    v_build.build_id,
                    v_build.state,
                    (v_build.complete AND v_tomb_hit = 0),
                    v_build.settlement_version,
                    v_build.source_time_utc,
                    CASE
                        WHEN v_build.source_time_utc IS NULL THEN NULL
                        ELSE GREATEST(0, pg_catalog.floor(EXTRACT(EPOCH FROM (p_now - v_build.source_time_utc)))::bigint)
                    END,
                    v_build.expires_at,
                    false,
                    v_build.policy_epoch,
                    v_build.permission_version,
                    v_build.mapping_version,
                    v_build.assignment_epoch,
                    v_build.app_grant_epoch,
                    v_build.last_event_id,
                    v_build.last_cursor,
                    v_build.last_purge_duration_us,
                    v_build.withdrawn_reason,
                    v_rows;
            END;
            $$;

            REVOKE ALL ON
                integration.aifina_settlement_projection_tombstones,
                integration.aifina_settlement_projection_revocations
            FROM PUBLIC;

            REVOKE ALL ON FUNCTION
                integration.aifina_projection_bind_build_security_v1(uuid, uuid, uuid, integer, timestamptz, timestamptz),
                integration.aifina_projection_purge_revoked_row_v1(uuid, uuid, text, text, text, text, text, uuid, text, char(3), text, integer, integer, integer, integer, integer, text, timestamptz),
                integration.aifina_projection_purge_revoked_scope_v1(uuid, uuid, text, text, text, text, integer, integer, integer, integer, integer, text, text, timestamptz),
                integration.aifina_projection_check_revocation_state_v1(uuid, uuid, text, text, text, text),
                integration.aifina_projection_publish_build_v2(uuid, uuid, uuid, integer, integer, integer, integer, integer, text, text, integer, integer, timestamptz),
                integration.aifina_projection_read_v2(uuid, uuid, text, text, text, text, integer, integer, integer, integer, integer, text, text, integer, integer, timestamptz)
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_projection_bind_build_security_v1(uuid, uuid, uuid, integer, timestamptz, timestamptz),
                integration.aifina_projection_purge_revoked_row_v1(uuid, uuid, text, text, text, text, text, uuid, text, char(3), text, integer, integer, integer, integer, integer, text, timestamptz),
                integration.aifina_projection_purge_revoked_scope_v1(uuid, uuid, text, text, text, text, integer, integer, integer, integer, integer, text, text, timestamptz),
                integration.aifina_projection_check_revocation_state_v1(uuid, uuid, text, text, text, text),
                integration.aifina_projection_publish_build_v2(uuid, uuid, uuid, integer, integer, integer, integer, integer, text, text, integer, integer, timestamptz),
                integration.aifina_projection_read_v2(uuid, uuid, text, text, text, text, integer, integer, integer, integer, integer, text, text, integer, integer, timestamptz)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_projection_read_v2(uuid, uuid, text, text, text, text, integer, integer, integer, integer, integer, text, text, integer, integer, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_publish_build_v2(uuid, uuid, uuid, integer, integer, integer, integer, integer, text, text, integer, integer, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_check_revocation_state_v1(uuid, uuid, text, text, text, text);
            DROP FUNCTION IF EXISTS integration.aifina_projection_purge_revoked_scope_v1(uuid, uuid, text, text, text, text, integer, integer, integer, integer, integer, text, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_purge_revoked_row_v1(uuid, uuid, text, text, text, text, text, uuid, text, char(3), text, integer, integer, integer, integer, integer, text, timestamptz);
            DROP FUNCTION IF EXISTS integration.aifina_projection_bind_build_security_v1(uuid, uuid, uuid, integer, timestamptz, timestamptz);

            -- Restore C62a v1 functions without references to dropped tables/columns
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

                IF NOT FOUND OR v_build.state NOT IN ('staging') OR v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build unavailable'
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
                        build_id, account_id, company_id, org_id, external_system,
                        row_key, deal_uuid, invoice_id, currency, document_status,
                        settlement_state, document_revision, settlement_version,
                        total_gross_minor, paid_minor, due_minor, open_item_present,
                        history_available, discrepancy_code, source_time_utc,
                        policy_epoch, permission_version, assignment_epoch, updated_at
                    ) VALUES (
                        p_build_id, p_account_id, p_company_id, v_build.org_id, v_build.external_system,
                        v_row_key, v_deal_uuid, v_invoice_id, v_row_currency, v_row->>'documentStatus',
                        v_row->>'settlementState', v_row->>'documentRevision', v_row->>'settlementVersion',
                        (v_row->'totalGross'->>'minor')::bigint, (v_row->'paid'->>'minor')::bigint, (v_row->'due'->>'minor')::bigint,
                        (v_row->>'openItemPresent')::boolean, (v_row->>'historyAvailable')::boolean,
                        NULLIF(v_row->>'discrepancyCode', ''), p_source_time_utc,
                        v_build.policy_epoch, v_build.permission_version, v_build.assignment_epoch, p_now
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
                v_event_id text;
                v_prev_event_id text;
                v_op_kind text;
                v_row_key text;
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

                IF NOT FOUND OR v_build.state NOT IN ('staging', 'published') OR v_build.cursor_stopped THEN
                    RAISE EXCEPTION 'aifina.subscription.stale_cursor: build unavailable'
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
                    v_op_kind := v_evt->>'opKind';
                    v_row_key := v_evt->>'rowKey';
                    v_row := v_evt->'row';

                    SELECT * INTO v_existing_evt
                    FROM integration.aifina_settlement_projection_events AS e
                    WHERE e.account_id = p_account_id
                      AND e.company_id = p_company_id
                      AND e.build_id = p_build_id
                      AND e.event_id = v_event_id;

                    IF FOUND THEN
                        IF v_existing_evt.body_digest = (v_evt->>'bodyDigest')
                            AND v_existing_evt.op_kind = v_op_kind
                            AND v_existing_evt.row_key = v_row_key
                            AND v_existing_evt.currency = (v_evt->>'currency')::char(3)
                            AND v_existing_evt.settlement_version = (v_evt->>'settlementVersion')
                        THEN
                            v_replayed := v_replayed + 1;
                            CONTINUE;
                        END IF;
                        RAISE EXCEPTION 'aifina.subscription.body_conflict: event % redelivered with conflicting payload', v_event_id
                            USING ERRCODE = 'P0001';
                    END IF;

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

                    IF v_op_kind = 'RESET_REQUIRED' THEN
                        RAISE EXCEPTION 'aifina.subscription.stale_cursor: RESET_REQUIRED received for event %', v_event_id
                            USING ERRCODE = 'P0001';
                    ELSIF v_op_kind = 'UPSERT' THEN
                        INSERT INTO integration.aifina_settlement_projection_rows (
                            build_id, account_id, company_id, org_id, external_system,
                            row_key, deal_uuid, invoice_id, currency, document_status,
                            settlement_state, document_revision, settlement_version,
                            total_gross_minor, paid_minor, due_minor, open_item_present,
                            history_available, discrepancy_code, source_time_utc,
                            policy_epoch, permission_version, assignment_epoch, updated_at
                        ) VALUES (
                            p_build_id, p_account_id, p_company_id, v_build.org_id, v_build.external_system,
                            v_row_key, (v_evt->>'dealUuid')::uuid, v_evt->>'invoiceId', (v_evt->>'currency')::char(3),
                            v_row->>'documentStatus', v_row->>'settlementState', v_row->>'documentRevision',
                            v_row->>'settlementVersion', (v_row->'totalGross'->>'minor')::bigint,
                            (v_row->'paid'->>'minor')::bigint, (v_row->'due'->>'minor')::bigint,
                            (v_row->>'openItemPresent')::boolean, (v_row->>'historyAvailable')::boolean,
                            NULLIF(v_row->>'discrepancyCode', ''), COALESCE(v_build.source_time_utc, p_now),
                            v_build.policy_epoch, v_build.permission_version, v_build.assignment_epoch, p_now
                        )
                        ON CONFLICT (account_id, company_id, build_id, row_key) DO UPDATE SET
                            document_status = EXCLUDED.document_status,
                            settlement_state = EXCLUDED.settlement_state,
                            settlement_version = EXCLUDED.settlement_version,
                            total_gross_minor = EXCLUDED.total_gross_minor,
                            paid_minor = EXCLUDED.paid_minor,
                            due_minor = EXCLUDED.due_minor,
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
                        build_id, account_id, company_id, event_id, prev_event_id,
                        commit_seq, op_kind, row_key, deal_uuid, invoice_id,
                        currency, settlement_version, body_digest, applied_at
                    ) VALUES (
                        p_build_id, p_account_id, p_company_id, v_event_id, v_prev_event_id,
                        (v_evt->>'commitSeq')::bigint, v_op_kind, v_row_key,
                        (v_evt->>'dealUuid')::uuid, v_evt->>'invoiceId', (v_evt->>'currency')::char(3),
                        v_evt->>'settlementVersion', v_evt->>'bodyDigest', p_now
                    );

                    v_last_event_id := v_event_id;
                    v_last_settlement_version := v_evt->>'settlementVersion';
                END LOOP;

                IF v_saw_tombstone THEN
                    v_complete := false;
                END IF;

                UPDATE integration.aifina_settlement_projection_builds AS b
                SET watermark_commit_seq = GREATEST(b.watermark_commit_seq, p_to_commit_seq),
                    last_commit_seq = GREATEST(b.last_commit_seq, p_to_commit_seq),
                    last_event_id = v_last_event_id,
                    last_cursor = COALESCE(p_next_cursor, b.last_cursor),
                    settlement_version = COALESCE(v_last_settlement_version, b.settlement_version),
                    complete = CASE WHEN v_saw_tombstone THEN false ELSE v_complete END,
                    updated_at = p_now
                WHERE b.build_id = p_build_id
                  AND b.account_id = p_account_id
                  AND b.company_id = p_company_id;

                RETURN QUERY SELECT v_applied, v_replayed, v_deleted, CASE WHEN v_saw_tombstone THEN false ELSE v_complete END, v_last_event_id, COALESCE(p_next_cursor, v_build.last_cursor);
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

                IF NOT FOUND OR v_build.state <> 'staging' OR NOT v_build.complete OR v_build.cursor_stopped THEN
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

            DROP TABLE IF EXISTS integration.aifina_settlement_projection_revocations;
            DROP TABLE IF EXISTS integration.aifina_settlement_projection_tombstones;

            ALTER TABLE integration.aifina_settlement_projection_builds
                DROP COLUMN IF EXISTS derived_totals_cleared,
                DROP COLUMN IF EXISTS revocation_state,
                DROP COLUMN IF EXISTS last_revocation_event_id,
                DROP COLUMN IF EXISTS last_purge_duration_us,
                DROP COLUMN IF EXISTS last_purged_at,
                DROP COLUMN IF EXISTS expires_at,
                DROP COLUMN IF EXISTS app_grant_epoch;
            SQL);
    }
};
