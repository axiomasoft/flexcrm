<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C45b — Additive expand migration adding `integration.aifina_basis_links_v2` with typed Aifina
 * document IDs (`doc_...`), permanent basis `B` uniqueness (`basis_key_sha256` + full basis columns),
 * PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` (4 InitPlan policies scoped `TO feed_owner, feed_maintenance`),
 * pinned `SECURITY DEFINER` v2 RPCs, and a rollback-safe write-freeze trigger on legacy
 * `integration.aifina_entity_links` blocking old UUID overwrites for migrated/frozen sources.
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
            CREATE TABLE IF NOT EXISTS integration.aifina_basis_links_v2 (
                id                        uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id                uuid NOT NULL,
                company_id                uuid NOT NULL,
                installation_id           text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(installation_id)) BETWEEN 1 AND 128),
                environment               text COLLATE "C" NOT NULL
                    CHECK (environment IN ('cloud', 'on_prem', 'staging', 'local')),
                tenant_org_id             text COLLATE "C" NOT NULL
                    CHECK (tenant_org_id ~ '^org_[0-9A-HJKMNP-TV-Z]{26}$'),
                external_system           text COLLATE "C" NOT NULL
                    CHECK (external_system ~ '^[A-Z0-9_]{2,64}$'),
                source_kind               text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(source_kind)) >= 1),
                source_id                 text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(source_id)) >= 1),
                target_kind               text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(target_kind)) >= 1),
                settlement_part_id        text COLLATE "C" NOT NULL
                    CHECK (settlement_part_id ~ '^[A-Za-z0-9._-]{1,64}$'),
                basis_key_sha256          char(64) COLLATE "C" NOT NULL
                    CHECK (basis_key_sha256 ~ '^[0-9a-f]{64}$'),
                target_doc_id             text COLLATE "C"
                    CHECK (target_doc_id IS NULL OR target_doc_id ~ '^[a-z]{3,4}_[0-7][0-9A-HJKMNP-TV-Z]{25}$'),
                legacy_external_entity_id uuid,
                cmd_receipt_id            text COLLATE "C"
                    CHECK (cmd_receipt_id IS NULL OR cmd_receipt_id ~ '^(rcp|cmd)_[0-9A-HJKMNP-TV-Z]{26}$'),
                snapshot_revision         integer
                    CHECK (snapshot_revision IS NULL OR snapshot_revision >= 1),
                attempt_key               char(64) COLLATE "C"
                    CHECK (attempt_key IS NULL OR attempt_key ~ '^[0-9a-f]{64}$'),
                body_digest_sha256        char(64) COLLATE "C"
                    CHECK (body_digest_sha256 IS NULL OR body_digest_sha256 ~ '^[0-9a-f]{64}$'),
                operation_id              uuid NOT NULL,
                link_state                text COLLATE "C" NOT NULL
                    CHECK (link_state IN (
                        'ready',
                        'in_flight',
                        'unknown',
                        'reconciled',
                        'conflict',
                        'isolated_zero_targets',
                        'isolated_ambiguous_multiple'
                    )),
                origin                    text COLLATE "C" NOT NULL
                    CHECK (origin IN ('v2_command', 'v2_event', 'legacy_backfill')),
                evidence_ref              text COLLATE "C",
                isolation_reason          text COLLATE "C",
                owner_role                text COLLATE "C",
                legacy_write_frozen       boolean NOT NULL DEFAULT false,
                created_at                timestamptz NOT NULL DEFAULT now(),
                updated_at                timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, basis_key_sha256),
                UNIQUE (account_id, company_id, installation_id, environment, tenant_org_id, external_system, source_kind, source_id, target_kind, settlement_part_id),
                CHECK (link_state <> 'reconciled' OR target_doc_id IS NOT NULL),
                CHECK (
                    link_state NOT IN ('isolated_zero_targets', 'isolated_ambiguous_multiple', 'conflict')
                    OR (isolation_reason IS NOT NULL AND owner_role IS NOT NULL)
                ),
                CHECK (
                    origin <> 'legacy_backfill'
                    OR link_state <> 'reconciled'
                    OR (evidence_ref IS NOT NULL AND char_length(btrim(evidence_ref)) >= 1)
                )
            );

            CREATE UNIQUE INDEX IF NOT EXISTS uq_aifina_basis_links_v2_target_doc
                ON integration.aifina_basis_links_v2 (account_id, company_id, tenant_org_id, external_system, target_doc_id)
                WHERE target_doc_id IS NOT NULL;

            CREATE INDEX IF NOT EXISTS idx_aifina_basis_links_v2_source
                ON integration.aifina_basis_links_v2 (account_id, company_id, source_kind, source_id);

            CREATE INDEX IF NOT EXISTS idx_aifina_basis_links_v2_legacy_uuid
                ON integration.aifina_basis_links_v2 (account_id, company_id, legacy_external_entity_id)
                WHERE legacy_external_entity_id IS NOT NULL;

            CREATE INDEX IF NOT EXISTS idx_aifina_basis_links_v2_frozen_source
                ON integration.aifina_basis_links_v2 (account_id, company_id, (source_kind || ':' || source_id))
                WHERE legacy_write_frozen = true;

            ALTER TABLE integration.aifina_basis_links_v2 ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.aifina_basis_links_v2 FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_aifina_basis_links_v2_sel ON integration.aifina_basis_links_v2
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_basis_links_v2_ins ON integration.aifina_basis_links_v2
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_aifina_basis_links_v2_upd ON integration.aifina_basis_links_v2
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE POLICY p_int_aifina_basis_links_v2_del ON integration.aifina_basis_links_v2
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                );

            CREATE OR REPLACE FUNCTION integration.aifina_upsert_basis_link_v2(
                p_id uuid,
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
                p_target_doc_id text,
                p_legacy_external_entity_id uuid,
                p_cmd_receipt_id text,
                p_snapshot_revision integer,
                p_attempt_key text,
                p_body_digest_sha256 text,
                p_operation_id uuid,
                p_link_state text,
                p_origin text,
                p_evidence_ref text,
                p_isolation_reason text,
                p_owner_role text,
                p_legacy_write_frozen boolean,
                p_now timestamptz
            ) RETURNS TABLE (
                link_id uuid,
                inserted boolean,
                link_state text,
                target_doc_id text,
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
                v_existing integration.aifina_basis_links_v2%ROWTYPE;
                v_effective_frozen boolean;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_upsert_basis_link_v2'
                        USING ERRCODE = '42501';
                END IF;

                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;
                IF v_ctx_company_id IS NULL OR v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 active company binding mismatch on integration.aifina_upsert_basis_link_v2'
                        USING ERRCODE = '42501';
                END IF;

                IF p_origin = 'legacy_backfill' AND p_link_state = 'reconciled'
                   AND (p_evidence_ref IS NULL OR char_length(btrim(p_evidence_ref)) = 0) THEN
                    RAISE EXCEPTION 'C45b unverified legacy pair cannot be marked reconciled'
                        USING ERRCODE = '22023';
                END IF;

                v_effective_frozen := COALESCE(p_legacy_write_frozen, false) OR (p_link_state = 'reconciled');

                SELECT *
                  INTO v_existing
                  FROM integration.aifina_basis_links_v2 AS b
                 WHERE b.account_id = p_account_id
                   AND b.company_id = p_company_id
                   AND b.basis_key_sha256 = p_basis_key_sha256
                 FOR UPDATE;

                IF FOUND THEN
                    -- Reject conflicting second target for the same basis B
                    IF v_existing.target_doc_id IS NOT NULL
                       AND p_target_doc_id IS DISTINCT FROM v_existing.target_doc_id THEN
                        RAISE EXCEPTION 'C45b conflicting target_doc_id for basis % (existing %, incoming %)',
                            p_basis_key_sha256, v_existing.target_doc_id, COALESCE(p_target_doc_id, 'NULL')
                            USING ERRCODE = '23505';
                    END IF;

                    -- Never allow overwriting a reconciled row with a non-reconciled or conflicting state
                    IF v_existing.link_state = 'reconciled' AND p_link_state <> 'reconciled' THEN
                        RAISE EXCEPTION 'C45b cannot downgrade reconciled basis % from reconciled to %',
                            p_basis_key_sha256, p_link_state
                            USING ERRCODE = '23505';
                    END IF;

                    -- Idempotent replay when target matches or transitioning from non-final state
                    UPDATE integration.aifina_basis_links_v2 AS b
                       SET target_doc_id = COALESCE(b.target_doc_id, p_target_doc_id),
                           legacy_external_entity_id = COALESCE(b.legacy_external_entity_id, p_legacy_external_entity_id),
                           cmd_receipt_id = COALESCE(b.cmd_receipt_id, p_cmd_receipt_id),
                           snapshot_revision = COALESCE(b.snapshot_revision, p_snapshot_revision),
                           attempt_key = COALESCE(b.attempt_key, p_attempt_key),
                           body_digest_sha256 = COALESCE(b.body_digest_sha256, p_body_digest_sha256),
                           link_state = CASE WHEN b.link_state = 'reconciled' THEN b.link_state ELSE p_link_state END,
                           evidence_ref = COALESCE(b.evidence_ref, p_evidence_ref),
                           isolation_reason = CASE WHEN p_link_state = 'reconciled' THEN NULL ELSE COALESCE(p_isolation_reason, b.isolation_reason) END,
                           owner_role = CASE WHEN p_link_state = 'reconciled' THEN COALESCE(b.owner_role, p_owner_role) ELSE COALESCE(p_owner_role, b.owner_role) END,
                           legacy_write_frozen = b.legacy_write_frozen OR v_effective_frozen,
                           updated_at = p_now
                     WHERE b.id = v_existing.id
                    RETURNING b.id, b.link_state, b.target_doc_id, b.legacy_write_frozen
                      INTO v_existing.id, v_existing.link_state, v_existing.target_doc_id, v_existing.legacy_write_frozen;

                    RETURN QUERY SELECT v_existing.id, false, v_existing.link_state, v_existing.target_doc_id, v_existing.legacy_write_frozen;
                    RETURN;
                END IF;

                INSERT INTO integration.aifina_basis_links_v2 (
                    id, account_id, company_id, installation_id, environment, tenant_org_id,
                    external_system, source_kind, source_id, target_kind, settlement_part_id,
                    basis_key_sha256, target_doc_id, legacy_external_entity_id, cmd_receipt_id,
                    snapshot_revision, attempt_key, body_digest_sha256, operation_id,
                    link_state, origin, evidence_ref, isolation_reason, owner_role,
                    legacy_write_frozen, created_at, updated_at
                ) VALUES (
                    p_id, p_account_id, p_company_id, p_installation_id, p_environment, p_tenant_org_id,
                    p_external_system, p_source_kind, p_source_id, p_target_kind, p_settlement_part_id,
                    p_basis_key_sha256, p_target_doc_id, p_legacy_external_entity_id, p_cmd_receipt_id,
                    p_snapshot_revision, p_attempt_key, p_body_digest_sha256, p_operation_id,
                    p_link_state, p_origin, p_evidence_ref, p_isolation_reason, p_owner_role,
                    v_effective_frozen, p_now, p_now
                );

                RETURN QUERY SELECT p_id, true, p_link_state, p_target_doc_id, v_effective_frozen;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_find_basis_link_by_key_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_basis_key_sha256 text
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                installation_id text,
                environment text,
                tenant_org_id text,
                external_system text,
                source_kind text,
                source_id text,
                target_kind text,
                settlement_part_id text,
                basis_key_sha256 char(64),
                target_doc_id text,
                legacy_external_entity_id uuid,
                cmd_receipt_id text,
                snapshot_revision integer,
                attempt_key char(64),
                body_digest_sha256 char(64),
                operation_id uuid,
                link_state text,
                origin text,
                evidence_ref text,
                isolation_reason text,
                owner_role text,
                legacy_write_frozen boolean,
                created_at timestamptz,
                updated_at timestamptz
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
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_find_basis_link_by_key_v2'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    b.id, b.account_id, b.company_id, b.installation_id, b.environment, b.tenant_org_id,
                    b.external_system, b.source_kind, b.source_id, b.target_kind, b.settlement_part_id,
                    b.basis_key_sha256, b.target_doc_id, b.legacy_external_entity_id, b.cmd_receipt_id,
                    b.snapshot_revision, b.attempt_key, b.body_digest_sha256, b.operation_id,
                    b.link_state, b.origin, b.evidence_ref, b.isolation_reason, b.owner_role,
                    b.legacy_write_frozen, b.created_at, b.updated_at
                FROM integration.aifina_basis_links_v2 AS b
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                  AND b.basis_key_sha256 = p_basis_key_sha256;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_find_basis_links_by_source_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_source_kind text,
                p_source_id text
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                installation_id text,
                environment text,
                tenant_org_id text,
                external_system text,
                source_kind text,
                source_id text,
                target_kind text,
                settlement_part_id text,
                basis_key_sha256 char(64),
                target_doc_id text,
                legacy_external_entity_id uuid,
                cmd_receipt_id text,
                snapshot_revision integer,
                attempt_key char(64),
                body_digest_sha256 char(64),
                operation_id uuid,
                link_state text,
                origin text,
                evidence_ref text,
                isolation_reason text,
                owner_role text,
                legacy_write_frozen boolean,
                created_at timestamptz,
                updated_at timestamptz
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
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_find_basis_links_by_source_v2'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    b.id, b.account_id, b.company_id, b.installation_id, b.environment, b.tenant_org_id,
                    b.external_system, b.source_kind, b.source_id, b.target_kind, b.settlement_part_id,
                    b.basis_key_sha256, b.target_doc_id, b.legacy_external_entity_id, b.cmd_receipt_id,
                    b.snapshot_revision, b.attempt_key, b.body_digest_sha256, b.operation_id,
                    b.link_state, b.origin, b.evidence_ref, b.isolation_reason, b.owner_role,
                    b.legacy_write_frozen, b.created_at, b.updated_at
                FROM integration.aifina_basis_links_v2 AS b
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                  AND b.source_kind = p_source_kind
                  AND b.source_id = p_source_id
                ORDER BY b.settlement_part_id ASC, b.id ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_find_basis_link_by_legacy_uuid_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_legacy_external_entity_id uuid
            ) RETURNS TABLE (
                id uuid,
                account_id uuid,
                company_id uuid,
                installation_id text,
                environment text,
                tenant_org_id text,
                external_system text,
                source_kind text,
                source_id text,
                target_kind text,
                settlement_part_id text,
                basis_key_sha256 char(64),
                target_doc_id text,
                legacy_external_entity_id uuid,
                cmd_receipt_id text,
                snapshot_revision integer,
                attempt_key char(64),
                body_digest_sha256 char(64),
                operation_id uuid,
                link_state text,
                origin text,
                evidence_ref text,
                isolation_reason text,
                owner_role text,
                legacy_write_frozen boolean,
                created_at timestamptz,
                updated_at timestamptz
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
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_find_basis_link_by_legacy_uuid_v2'
                        USING ERRCODE = '42501';
                END IF;

                RETURN QUERY
                SELECT
                    b.id, b.account_id, b.company_id, b.installation_id, b.environment, b.tenant_org_id,
                    b.external_system, b.source_kind, b.source_id, b.target_kind, b.settlement_part_id,
                    b.basis_key_sha256, b.target_doc_id, b.legacy_external_entity_id, b.cmd_receipt_id,
                    b.snapshot_revision, b.attempt_key, b.body_digest_sha256, b.operation_id,
                    b.link_state, b.origin, b.evidence_ref, b.isolation_reason, b.owner_role,
                    b.legacy_write_frozen, b.created_at, b.updated_at
                FROM integration.aifina_basis_links_v2 AS b
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                  AND b.legacy_external_entity_id = p_legacy_external_entity_id
                ORDER BY b.created_at ASC, b.id ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION integration.aifina_is_legacy_write_frozen_v2(
                p_account_id uuid,
                p_company_id uuid,
                p_source_kind text,
                p_source_id text
            ) RETURNS boolean
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            DECLARE
                v_ctx_account_id uuid;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_is_legacy_write_frozen_v2'
                        USING ERRCODE = '42501';
                END IF;

                RETURN EXISTS (
                    SELECT 1
                      FROM integration.aifina_basis_links_v2 AS b
                     WHERE b.account_id = p_account_id
                       AND b.company_id = p_company_id
                       AND b.company_id = ANY((SELECT access.ctx_visible_company_ids())::uuid[])
                       AND b.source_kind = p_source_kind
                       AND b.source_id = p_source_id
                       AND b.legacy_write_frozen = true
                );
            END;
            $$;

            -- Rollback-safe guard: blocks legacy v1 UUID writes on integration.aifina_entity_links
            -- for any source that already has a frozen/reconciled v2 basis link.
            CREATE OR REPLACE FUNCTION integration.aifina_block_frozen_legacy_write_v2()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            BEGIN
                IF EXISTS (
                    SELECT 1
                      FROM integration.aifina_basis_links_v2 AS b
                     WHERE b.account_id = NEW.account_id
                       AND b.company_id = NEW.company_id
                       AND b.legacy_write_frozen = true
                       AND (b.source_kind || ':' || b.source_id) = NEW.local_entity_ref
                ) THEN
                    RAISE EXCEPTION 'C45b legacy write frozen for basis-migrated source %', NEW.local_entity_ref
                        USING ERRCODE = '42501';
                END IF;

                RETURN NEW;
            END;
            $$;

            DROP TRIGGER IF EXISTS trg_aifina_entity_links_block_frozen_v2 ON integration.aifina_entity_links;
            CREATE TRIGGER trg_aifina_entity_links_block_frozen_v2
                BEFORE INSERT OR UPDATE ON integration.aifina_entity_links
                FOR EACH ROW
                EXECUTE FUNCTION integration.aifina_block_frozen_legacy_write_v2();

            REVOKE ALL ON integration.aifina_basis_links_v2 FROM PUBLIC;

            REVOKE ALL ON FUNCTION
                integration.aifina_upsert_basis_link_v2(uuid, uuid, uuid, text, text, text, text, text, text, text, text, text, text, uuid, text, integer, text, text, uuid, text, text, text, text, text, boolean, timestamptz),
                integration.aifina_find_basis_link_by_key_v2(uuid, uuid, text),
                integration.aifina_find_basis_links_by_source_v2(uuid, uuid, text, text),
                integration.aifina_find_basis_link_by_legacy_uuid_v2(uuid, uuid, uuid),
                integration.aifina_is_legacy_write_frozen_v2(uuid, uuid, text, text),
                integration.aifina_block_frozen_legacy_write_v2()
            FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION
                integration.aifina_upsert_basis_link_v2(uuid, uuid, uuid, text, text, text, text, text, text, text, text, text, text, uuid, text, integer, text, text, uuid, text, text, text, text, text, boolean, timestamptz),
                integration.aifina_find_basis_link_by_key_v2(uuid, uuid, text),
                integration.aifina_find_basis_links_by_source_v2(uuid, uuid, text, text),
                integration.aifina_find_basis_link_by_legacy_uuid_v2(uuid, uuid, uuid),
                integration.aifina_is_legacy_write_frozen_v2(uuid, uuid, text, text)
            TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_aifina_entity_links_block_frozen_v2 ON integration.aifina_entity_links;
            DROP FUNCTION IF EXISTS integration.aifina_block_frozen_legacy_write_v2();
            DROP FUNCTION IF EXISTS integration.aifina_is_legacy_write_frozen_v2(uuid, uuid, text, text);
            DROP FUNCTION IF EXISTS integration.aifina_find_basis_link_by_legacy_uuid_v2(uuid, uuid, uuid);
            DROP FUNCTION IF EXISTS integration.aifina_find_basis_links_by_source_v2(uuid, uuid, text, text);
            DROP FUNCTION IF EXISTS integration.aifina_find_basis_link_by_key_v2(uuid, uuid, text);
            DROP FUNCTION IF EXISTS integration.aifina_upsert_basis_link_v2(uuid, uuid, uuid, text, text, text, text, text, text, text, text, text, text, uuid, text, integer, text, text, uuid, text, text, text, text, text, boolean, timestamptz);
            DROP TABLE IF EXISTS integration.aifina_basis_links_v2;
            SQL);
    }
};
