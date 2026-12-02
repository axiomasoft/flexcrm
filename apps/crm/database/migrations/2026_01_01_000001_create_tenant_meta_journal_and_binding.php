<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * Bootstrap tenant migration (`bootstrap_meta`, `seq: 1`, `ADR-N34`, `S07`, `S08`).
 *
 * Provisions:
 * 1. `meta.schema_migrations` journal with `ENABLE + FORCE ROW LEVEL SECURITY`,
 *    4 per-command InitPlan policies + 1 `crm_core_maintenance` policy + `GRANT MAINTAIN`
 *    and zero privileges for any `*_runtime` or `*_worker` role.
 * 2. `SECURITY DEFINER` journal API (`meta.list_applied_migrations_v1()`,
 *    `meta.record_migration_applied_v1(...)`) with pinned `search_path = pg_catalog, meta, pg_temp`,
 *    strict `session_user ~ '_migrator$'` enforcement (`SQLSTATE 42501`), and checksum drift
 *    detection (`SQLSTATE P0002`) — requiring zero cross-cell membership in `crm_core_owner` (V1).
 * 3. Singleton `public.tenant_binding` table for template/account identity and signed `schema_digest`.
 */
return new class extends FlexTenantMigration {
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'meta';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'meta') THEN
                    CREATE SCHEMA meta AUTHORIZATION crm_core_owner;
                END IF;
            END
            $$;
            REVOKE ALL ON SCHEMA meta FROM PUBLIC;
            GRANT USAGE, CREATE ON SCHEMA meta TO crm_core_owner, crm_core_migrator;
            GRANT USAGE ON SCHEMA meta TO
                crm_core_maintenance,
                office_files_migrator,
                messenger_migrator,
                feed_migrator,
                ai_gateway_migrator;

            CREATE TABLE IF NOT EXISTS meta.schema_migrations (
                seq               integer     NOT NULL UNIQUE CHECK (seq >= 1),
                migration_id      text        PRIMARY KEY CHECK (
                    migration_id ~ '^[a-z0-9_]+:[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+$'
                ),
                cell_id           text        NOT NULL CHECK (
                    cell_id IN ('meta', 'crm', 'files', 'messenger', 'feed', 'ai', 'vertical', 'chassis')
                ),
                phase             text        NOT NULL CHECK (
                    phase IN ('bootstrap_meta', 'kernel_infra', 'core_cells', 'vertical_packs')
                ),
                ddl_phase         text        NOT NULL DEFAULT 'expand' CHECK (
                    ddl_phase IN ('expand', 'validate', 'contract')
                ),
                checksum_sha256   char(64)    NOT NULL CHECK (checksum_sha256 ~ '^[0-9a-f]{64}$'),
                executed_by_role  text        NOT NULL CHECK (executed_by_role ~ '_migrator$'),
                execution_time_ms integer     NOT NULL CHECK (execution_time_ms >= 0),
                applied_at        timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );

            ALTER TABLE meta.schema_migrations ENABLE ROW LEVEL SECURITY;
            ALTER TABLE meta.schema_migrations FORCE ROW LEVEL SECURITY;

            REVOKE ALL ON TABLE meta.schema_migrations FROM PUBLIC;
            REVOKE ALL ON TABLE meta.schema_migrations FROM
                crm_core_runtime, crm_core_worker,
                office_files_runtime, office_files_worker,
                messenger_runtime, messenger_worker,
                feed_runtime, feed_worker,
                ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE meta.schema_migrations TO crm_core_maintenance;

            DROP POLICY IF EXISTS meta_schema_migrations_select ON meta.schema_migrations;
            DROP POLICY IF EXISTS meta_schema_migrations_insert ON meta.schema_migrations;
            DROP POLICY IF EXISTS meta_schema_migrations_update ON meta.schema_migrations;
            DROP POLICY IF EXISTS meta_schema_migrations_delete ON meta.schema_migrations;
            DROP POLICY IF EXISTS meta_schema_migrations_maint ON meta.schema_migrations;

            CREATE POLICY meta_schema_migrations_select
                ON meta.schema_migrations
                AS PERMISSIVE FOR SELECT
                TO crm_core_owner, crm_core_migrator, office_files_migrator, messenger_migrator, feed_migrator, ai_gateway_migrator
                USING (
                    (SELECT NULLIF(pg_catalog.current_setting('meta.migration_cell', true), '')) IN ('*', cell_id)
                );

            CREATE POLICY meta_schema_migrations_insert
                ON meta.schema_migrations
                AS PERMISSIVE FOR INSERT
                TO crm_core_owner
                WITH CHECK (
                    cell_id = (SELECT NULLIF(pg_catalog.current_setting('meta.migration_cell', true), ''))
                );

            CREATE POLICY meta_schema_migrations_update
                ON meta.schema_migrations
                AS PERMISSIVE FOR UPDATE
                TO crm_core_owner
                USING (
                    cell_id = (SELECT NULLIF(pg_catalog.current_setting('meta.migration_cell', true), ''))
                )
                WITH CHECK (
                    cell_id = (SELECT NULLIF(pg_catalog.current_setting('meta.migration_cell', true), ''))
                );

            CREATE POLICY meta_schema_migrations_delete
                ON meta.schema_migrations
                AS PERMISSIVE FOR DELETE
                TO crm_core_owner
                USING (
                    cell_id = (SELECT NULLIF(pg_catalog.current_setting('meta.migration_cell', true), ''))
                    AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.migration_down_authorized', true), '')) = '1'
                );

            CREATE POLICY meta_schema_migrations_maint
                ON meta.schema_migrations
                AS PERMISSIVE FOR ALL
                TO crm_core_maintenance
                USING (true)
                WITH CHECK (true);

            CREATE OR REPLACE FUNCTION meta.list_applied_migrations_v1()
            RETURNS TABLE (
                seq               integer,
                migration_id      text,
                cell_id           text,
                phase             text,
                ddl_phase         text,
                checksum_sha256   char(64),
                executed_by_role  text,
                execution_time_ms integer,
                applied_at        timestamptz
            )
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, meta, pg_temp
            AS $$
            BEGIN
                IF session_user !~ '_migrator$' AND session_user <> 'crm_core_maintenance' THEN
                    RAISE EXCEPTION 'Only *_migrator roles or crm_core_maintenance may list schema migrations'
                        USING ERRCODE = '42501';
                END IF;

                PERFORM pg_catalog.set_config('meta.migration_cell', '*', true);

                RETURN QUERY
                SELECT m.seq, m.migration_id, m.cell_id, m.phase, m.ddl_phase,
                       m.checksum_sha256, m.executed_by_role, m.execution_time_ms, m.applied_at
                  FROM meta.schema_migrations m
                 ORDER BY m.seq ASC;
            END;
            $$;

            CREATE OR REPLACE FUNCTION meta.record_migration_applied_v1(
                p_seq               integer,
                p_migration_id      text,
                p_cell_id           text,
                p_phase             text,
                p_ddl_phase         text,
                p_checksum_sha256   char(64),
                p_execution_time_ms integer
            )
            RETURNS void
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, meta, pg_temp
            AS $$
            DECLARE
                v_existing      char(64);
                v_allowed_cells text[];
            BEGIN
                IF session_user !~ '_migrator$' THEN
                    RAISE EXCEPTION 'Only *_migrator roles may record schema migrations'
                        USING ERRCODE = '42501';
                END IF;

                v_allowed_cells := CASE session_user
                    WHEN 'crm_core_migrator'     THEN ARRAY['meta', 'crm', 'vertical']
                    WHEN 'office_files_migrator' THEN ARRAY['files']
                    WHEN 'messenger_migrator'    THEN ARRAY['messenger']
                    WHEN 'feed_migrator'         THEN ARRAY['feed']
                    WHEN 'ai_gateway_migrator'   THEN ARRAY['ai']
                    ELSE NULL
                END;

                IF v_allowed_cells IS NULL
                    OR p_cell_id IS NULL
                    OR NOT (p_cell_id = ANY (v_allowed_cells)) THEN
                    RAISE EXCEPTION 'Role % is not authorized to record migrations for cell %',
                        session_user, COALESCE(p_cell_id, '<null>')
                        USING ERRCODE = '42501';
                END IF;

                IF p_migration_id IS NULL
                    OR pg_catalog.split_part(p_migration_id, ':', 1) <> p_cell_id THEN
                    RAISE EXCEPTION 'Migration ID % does not match cell %',
                        COALESCE(p_migration_id, '<null>'), p_cell_id
                        USING ERRCODE = '42501';
                END IF;

                PERFORM pg_catalog.set_config('meta.migration_cell', p_cell_id, true);

                SELECT checksum_sha256
                  INTO v_existing
                  FROM meta.schema_migrations
                 WHERE migration_id = p_migration_id;

                IF FOUND THEN
                    IF v_existing <> p_checksum_sha256 THEN
                        RAISE EXCEPTION 'Migration checksum drift for %: expected %, got %',
                            p_migration_id, v_existing, p_checksum_sha256
                            USING ERRCODE = 'P0002';
                    END IF;

                    RETURN;
                END IF;

                INSERT INTO meta.schema_migrations (
                    seq, migration_id, cell_id, phase, ddl_phase,
                    checksum_sha256, executed_by_role, execution_time_ms
                )
                VALUES (
                    p_seq, p_migration_id, p_cell_id, p_phase, p_ddl_phase,
                    p_checksum_sha256, session_user, p_execution_time_ms
                );
            END;
            $$;

            REVOKE ALL ON FUNCTION meta.list_applied_migrations_v1() FROM PUBLIC;
            REVOKE ALL ON FUNCTION meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer) FROM PUBLIC;

            GRANT EXECUTE ON FUNCTION meta.list_applied_migrations_v1() TO
                crm_core_migrator, crm_core_maintenance,
                office_files_migrator, messenger_migrator, feed_migrator, ai_gateway_migrator;

            GRANT EXECUTE ON FUNCTION meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer) TO
                crm_core_migrator, office_files_migrator, messenger_migrator, feed_migrator, ai_gateway_migrator;

            DO $$
            BEGIN
                IF pg_catalog.to_regclass('public.tenant_binding') IS NULL THEN
                    CREATE TABLE public.tenant_binding (
                        binding_id              smallint    PRIMARY KEY DEFAULT 1 CHECK (binding_id = 1),
                        plane_kind              text        NOT NULL CHECK (plane_kind IN ('tenant_template', 'tenant_data')),
                        account_id              uuid        NULL,
                        incarnation             bigint      NOT NULL DEFAULT 1 CHECK (incarnation >= 1),
                        recovery_generation     bigint      NOT NULL DEFAULT 0 CHECK (recovery_generation >= 0),
                        resource_ref            text        NOT NULL CHECK (
                            (plane_kind = 'tenant_template' AND account_id IS NULL AND resource_ref ~ '^template:template_flexcrm_v[0-9]+$') OR
                            (plane_kind = 'tenant_data'     AND account_id IS NOT NULL AND resource_ref = 'account:' || account_id::text)
                        ),
                        template_version        integer     NOT NULL CHECK (template_version >= 1),
                        schema_digest           char(64)    NOT NULL CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
                        schema_digest_signature text        NULL,
                        signing_kid             text        NULL,
                        legal_hold_active       boolean     NOT NULL DEFAULT false,
                        bound_at                timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                        updated_at              timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
                    );
                END IF;
            END
            $$;

            REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC;
            GRANT SELECT ON TABLE public.tenant_binding TO
                crm_core_runtime, crm_core_worker, crm_core_maintenance,
                office_files_runtime, office_files_worker, office_files_maintenance,
                messenger_runtime, messenger_worker, messenger_maintenance,
                feed_runtime, feed_worker, feed_maintenance,
                ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                flexcrm_archiver;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer);
            DROP FUNCTION IF EXISTS meta.list_applied_migrations_v1();
            DROP TABLE IF EXISTS meta.schema_migrations;
            SQL);
    }
};
