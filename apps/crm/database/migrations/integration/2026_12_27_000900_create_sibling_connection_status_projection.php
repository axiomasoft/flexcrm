<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * C74-BLK-02 / DEV-C74-04 — Additive expand migration implementing the live PostgreSQL
 * `sibling.connection.status` read projection (`integration.sibling_connection_bindings` +
 * `integration.aifina_sibling_connection_status_v1`) over real `integration.aifina_sync_intents`,
 * `integration.aifina_export_cursors`, and `integration.aifina_reconciliation_runs`.
 *
 * Guarantees (`S07`, `S08`, `Z309`, `Z310`, `Z311`):
 * - PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` with 4 InitPlan policies scoped
 *   `TO feed_owner, feed_maintenance`; zero direct runtime table grants.
 * - `SECURITY DEFINER` with pinned `SET search_path = pg_catalog, integration, pg_temp`.
 * - Strict tenant and active-company binding checks (`ERRCODE = '42501'`).
 * - Exposes zero `payload_jcs`, zero `idempotency_key`, zero credentials, and zero requisites.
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

            CREATE TABLE IF NOT EXISTS integration.sibling_connection_bindings (
                id                       uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id               uuid NOT NULL,
                company_id               uuid NOT NULL,
                installation_id          text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(installation_id)) BETWEEN 1 AND 128),
                org_id                   text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(org_id)) BETWEEN 1 AND 128),
                environment              text COLLATE "C" NOT NULL
                    CHECK (environment IN ('cloud', 'on_prem', 'staging', 'local')),
                mapping_version          text COLLATE "C" NOT NULL
                    CHECK (char_length(btrim(mapping_version)) BETWEEN 1 AND 64),
                mapping_confirmed        boolean NOT NULL DEFAULT false,
                assignment_epoch         integer NOT NULL
                    CHECK (assignment_epoch >= 1),
                owner_decision_confirmed boolean NOT NULL DEFAULT false,
                owner_contact            text COLLATE "C",
                owner_decided_at         timestamptz,
                active                   boolean NOT NULL DEFAULT true,
                created_at               timestamptz NOT NULL DEFAULT now(),
                updated_at               timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, company_id, installation_id, org_id)
            );

            CREATE INDEX IF NOT EXISTS idx_sibling_conn_bindings_active
                ON integration.sibling_connection_bindings (account_id, company_id)
                WHERE active = true;

            ALTER TABLE integration.sibling_connection_bindings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE integration.sibling_connection_bindings FORCE ROW LEVEL SECURITY;

            CREATE POLICY p_int_sibling_conn_bindings_sel ON integration.sibling_connection_bindings
                AS PERMISSIVE FOR SELECT TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_sibling_conn_bindings_ins ON integration.sibling_connection_bindings
                AS PERMISSIVE FOR INSERT TO feed_owner, feed_maintenance
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
                );

            CREATE POLICY p_int_sibling_conn_bindings_upd ON integration.sibling_connection_bindings
                AS PERMISSIVE FOR UPDATE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                )
                WITH CHECK (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE POLICY p_int_sibling_conn_bindings_del ON integration.sibling_connection_bindings
                AS PERMISSIVE FOR DELETE TO feed_owner, feed_maintenance
                USING (
                    account_id = (SELECT COALESCE(access.ctx_account_id(), NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid))
                    AND company_id = ANY((SELECT access.ctx_visible_company_ids()))
                );

            CREATE OR REPLACE FUNCTION integration.aifina_sibling_connection_status_v1(
                p_account_id uuid,
                p_company_id uuid
            ) RETURNS jsonb
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, integration, pg_temp
            AS $$
            #variable_conflict use_column
            DECLARE
                v_ctx_account_id uuid;
                v_ctx_company_id uuid;
                v_bindings jsonb;
                v_intents jsonb;
                v_unfinished_count integer;
                v_unknown_o4_count integer;
                v_recon jsonb;
                v_warnings jsonb := '[]'::jsonb;
            BEGIN
                v_ctx_account_id := COALESCE(
                    access.ctx_account_id(),
                    NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid
                );
                v_ctx_company_id := NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid;

                IF v_ctx_account_id IS NULL OR v_ctx_account_id IS DISTINCT FROM p_account_id THEN
                    RAISE EXCEPTION 'S08 tenant binding mismatch on integration.aifina_sibling_connection_status_v1'
                        USING ERRCODE = '42501';
                END IF;
                IF v_ctx_company_id IS NOT NULL AND v_ctx_company_id IS DISTINCT FROM p_company_id THEN
                    RAISE EXCEPTION 'S08 company scope mismatch on integration.aifina_sibling_connection_status_v1'
                        USING ERRCODE = '42501';
                END IF;

                SELECT COALESCE(
                    pg_catalog.jsonb_agg(
                        pg_catalog.jsonb_build_object(
                            'company_id', b.company_id::text,
                            'installation_id', b.installation_id,
                            'org_id', b.org_id,
                            'environment', b.environment,
                            'mapping_version', b.mapping_version,
                            'mapping_confirmed', b.mapping_confirmed,
                            'assignment_epoch', b.assignment_epoch,
                            'owner_decision_confirmed', b.owner_decision_confirmed,
                            'owner_contact', b.owner_contact,
                            'owner_decided_at', CASE
                                WHEN b.owner_decided_at IS NULL THEN NULL
                                ELSE pg_catalog.to_char(b.owner_decided_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                            END
                        )
                        ORDER BY b.assignment_epoch DESC, b.id ASC
                    ),
                    '[]'::jsonb
                )
                INTO v_bindings
                FROM integration.sibling_connection_bindings AS b
                WHERE b.account_id = p_account_id
                  AND b.company_id = p_company_id
                  AND b.active = true;

                SELECT
                    COALESCE(
                        pg_catalog.jsonb_agg(
                            pg_catalog.jsonb_build_object(
                                'operation_id', s.operation_id::text,
                                'company_id', s.company_id::text,
                                'delivery_state', s.delivery_state,
                                'cursor_seq', s.cursor_seq,
                                'attempt_count', s.attempt_count,
                                'q4_verified', (s.delivery_state = 'posted_confirmed'),
                                'last_error_code', s.last_error_code,
                                'updated_at', pg_catalog.to_char(s.updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                            )
                            ORDER BY s.cursor_seq ASC
                        ),
                        '[]'::jsonb
                    ),
                    COUNT(*)::integer,
                    COUNT(*) FILTER (WHERE s.delivery_state IN ('pending', 'in_flight', 'uncertain'))::integer
                INTO v_intents, v_unfinished_count, v_unknown_o4_count
                FROM integration.aifina_sync_intents AS s
                WHERE s.account_id = p_account_id
                  AND s.company_id = p_company_id
                  AND s.delivery_state IN (
                      'pending',
                      'in_flight',
                      'uncertain',
                      'delivered_awaiting_posting',
                      'discrepancy_flagged',
                      'dead_letter'
                  );

                SELECT pg_catalog.jsonb_build_object(
                    'cursor_seq', COALESCE(c.acked_cursor_seq, 0),
                    'status', COALESCE(r.status, 'unknown'),
                    'executed_at', CASE
                        WHEN r.executed_at IS NULL THEN NULL
                        ELSE pg_catalog.to_char(r.executed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
                    END,
                    'diff_gross_minor', r.diff_gross_minor
                )
                INTO v_recon
                FROM (SELECT 1 AS anchor) AS a
                LEFT JOIN LATERAL (
                    SELECT ec.acked_cursor_seq
                    FROM integration.aifina_export_cursors AS ec
                    WHERE ec.account_id = p_account_id
                      AND ec.company_id = p_company_id
                    ORDER BY ec.updated_at DESC
                    LIMIT 1
                ) AS c ON true
                LEFT JOIN LATERAL (
                    SELECT rr.status, rr.executed_at, rr.diff_gross_minor
                    FROM integration.aifina_reconciliation_runs AS rr
                    WHERE rr.account_id = p_account_id
                      AND rr.company_id = p_company_id
                    ORDER BY rr.executed_at DESC
                    LIMIT 1
                ) AS r ON true;

                IF v_unknown_o4_count > 0 THEN
                    v_warnings := v_warnings || '["unknown_o4_outcome"]'::jsonb;
                END IF;
                IF v_unfinished_count > 0 THEN
                    v_warnings := v_warnings || '["unfinished_sync_intent"]'::jsonb;
                END IF;

                RETURN pg_catalog.jsonb_build_object(
                    'view', 'sibling.connection.status',
                    'account_id', p_account_id::text,
                    'company_id', p_company_id::text,
                    'pair_bindings', v_bindings,
                    'sync_intents', v_intents,
                    'local_reconciliation_position', v_recon,
                    'has_unknown_o4', (v_unknown_o4_count > 0),
                    'unfinished_intent_count', v_unfinished_count,
                    'q4_verified', (v_unknown_o4_count = 0),
                    'warnings', v_warnings
                );
            END;
            $$;

            REVOKE ALL ON integration.sibling_connection_bindings FROM PUBLIC;
            REVOKE ALL ON FUNCTION integration.aifina_sibling_connection_status_v1(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION integration.aifina_sibling_connection_status_v1(uuid, uuid)
                TO crm_core_runtime, crm_core_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS integration.aifina_sibling_connection_status_v1(uuid, uuid);
            DROP TABLE IF EXISTS integration.sibling_connection_bindings;
            SQL);
    }
};
