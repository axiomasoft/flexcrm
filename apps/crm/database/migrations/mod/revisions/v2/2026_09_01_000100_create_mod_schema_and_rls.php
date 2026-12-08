<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E9.1 — Tenant Data Plane schema `mod` (`mod.installed_apps`, `mod.seeded_artifacts`,
 * `mod.lifecycle_events`) with PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` and
 * 4 per-command InitPlan policies (`CF-11`: zero `mod.app_seat_assignments` tables).
 */
return new class extends FlexTenantMigration
{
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
        return 'mod';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS mod AUTHORIZATION crm_core_owner;

            CREATE OR REPLACE FUNCTION access.ctx_account_id() RETURNS uuid
            LANGUAGE sql STABLE PARALLEL SAFE SECURITY INVOKER SET search_path = pg_catalog, pg_temp
            AS $$ SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid $$;
            CREATE OR REPLACE FUNCTION access.ctx_visible_company_ids() RETURNS uuid[]
            LANGUAGE sql STABLE PARALLEL SAFE SECURITY INVOKER SET search_path = pg_catalog, pg_temp
            AS $$
                SELECT COALESCE(CASE WHEN left(ids, 1) = '{' THEN ids::uuid[]
                                     ELSE string_to_array(ids, ',')::uuid[] END, ARRAY[]::uuid[])
                  FROM (SELECT NULLIF(btrim(current_setting('flexcrm.visible_company_ids', true)), '') AS ids) scope
            $$;
            REVOKE ALL ON FUNCTION access.ctx_account_id(), access.ctx_visible_company_ids() FROM PUBLIC;
            GRANT USAGE ON SCHEMA access TO feed_owner, feed_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_account_id(), access.ctx_visible_company_ids()
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance, feed_owner, feed_maintenance;

            -- The original step 51 used this name for the Packman registry.
            -- Renaming it by OID preserves every row, FK, ACL and the N−1 org view.
            DO $registry$
            BEGIN
                IF EXISTS (
                    SELECT FROM pg_catalog.pg_class c
                    JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid
                    WHERE c.oid = pg_catalog.to_regclass('mod.installed_apps') AND c.relkind = 'r'
                      AND a.attname = 'schema_version' AND NOT a.attisdropped
                ) THEN
                    IF NOT EXISTS (
                        SELECT FROM pg_catalog.pg_rewrite r
                        JOIN pg_catalog.pg_depend d ON d.classid = 'pg_catalog.pg_rewrite'::regclass AND d.objid = r.oid
                        WHERE r.ev_class = pg_catalog.to_regclass('org.mod_modules') AND r.rulename = '_RETURN'
                          AND d.refclassid = 'pg_catalog.pg_class'::regclass
                          AND d.refobjid = 'mod.installed_apps'::regclass
                    ) THEN
                        RAISE EXCEPTION 'Cannot identify the legacy Packman registry';
                    END IF;
                    ALTER TABLE mod.installed_apps RENAME TO modules;
                END IF;
            END
            $registry$;

            CREATE TABLE IF NOT EXISTS mod.installed_apps (
                id                      uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id              uuid NOT NULL,
                app_code                text COLLATE "C" NOT NULL
                    CHECK (app_code ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
                slug                    text COLLATE "C" NOT NULL
                    CHECK (slug ~ '^[a-z][a-z0-9_]{1,30}$'),
                delivery_tier           text COLLATE "C" NOT NULL
                    CHECK (delivery_tier IN ('blueprint_pack', 'native_vertical', 'external_app')),
                trust_tier              text COLLATE "C" NOT NULL
                    CHECK (trust_tier IN ('first_party_native', 'first_party_sibling', 'verified_partner')),
                tariff_slot             text COLLATE "C" NOT NULL
                    CHECK (tariff_slot ~ '^(plan:base|app:[a-z0-9_]{2,31})$'),
                companion_external_slot text COLLATE "C"
                    CHECK (companion_external_slot IS NULL OR companion_external_slot ~ '^app:[a-z0-9_]{2,31}_external$'),
                lifecycle_state         text COLLATE "C" NOT NULL DEFAULT 'available'
                    CHECK (lifecycle_state IN (
                        'available', 'provisioning_seed', 'active',
                        'grace_over_quota', 'suspended_readonly',
                        'offboarding_export', 'archived_pending_purge', 'purged'
                    )),
                installed_version       text COLLATE "C" NOT NULL,
                seed_checksum_sha256    char(64) NOT NULL,
                service_principal_id    uuid,
                webhook_secret_enc      bytea,
                webhook_prev_secret_enc bytea,
                webhook_secret_kid      text COLLATE "C",
                offboard_archive_s3_uri text,
                purge_eligible_after    timestamptz,
                manifest_snapshot       jsonb NOT NULL,
                installed_by            uuid NOT NULL,
                installed_at            timestamptz NOT NULL DEFAULT now(),
                updated_at              timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, app_code),
                UNIQUE (account_id, slug)
            );

            CREATE INDEX IF NOT EXISTS idx_mod_installed_apps_active_lookup
                ON mod.installed_apps (account_id, lifecycle_state, tariff_slot)
                INCLUDE (slug, delivery_tier, trust_tier, installed_version);

            CREATE TABLE IF NOT EXISTS mod.seeded_artifacts (
                id                     uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id             uuid NOT NULL,
                installed_app_id       uuid NOT NULL REFERENCES mod.installed_apps(id) ON DELETE CASCADE,
                artifact_kind          text COLLATE "C" NOT NULL
                    CHECK (artifact_kind IN (
                        'role_preset', 'saved_view', 'smart_process', 'board_pipeline',
                        'automation_rule', 'typst_template', 'settings_defaults', 'placement_binding'
                    )),
                artifact_key           text COLLATE "C" NOT NULL,
                target_entity_ref      text COLLATE "C",
                vendor_version         text COLLATE "C" NOT NULL,
                vendor_payload_sha256  char(64) NOT NULL,
                current_payload_sha256 char(64) NOT NULL,
                is_user_customized     boolean GENERATED ALWAYS AS (vendor_payload_sha256 <> current_payload_sha256) STORED,
                synced_at              timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, installed_app_id, artifact_kind, artifact_key)
            );

            CREATE TABLE IF NOT EXISTS mod.lifecycle_events (
                id                uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id        uuid NOT NULL,
                installed_app_id  uuid NOT NULL REFERENCES mod.installed_apps(id) ON DELETE RESTRICT,
                from_state        text COLLATE "C" NOT NULL,
                to_state          text COLLATE "C" NOT NULL,
                operation_id      uuid NOT NULL,
                idempotency_key   text COLLATE "C" NOT NULL,
                actor_id          uuid NOT NULL,
                reason_code       text COLLATE "C" NOT NULL,
                details_json      jsonb NOT NULL DEFAULT '{}'::jsonb,
                occurred_at       timestamptz NOT NULL DEFAULT now(),
                UNIQUE (account_id, idempotency_key)
            );

            CREATE INDEX IF NOT EXISTS idx_mod_lifecycle_events_app_time
                ON mod.lifecycle_events (account_id, installed_app_id, occurred_at DESC);

            DO $$
            DECLARE
                tbl text;
            BEGIN
                FOREACH tbl IN ARRAY ARRAY['installed_apps', 'seeded_artifacts', 'lifecycle_events'] LOOP
                    EXECUTE format('ALTER TABLE mod.%I ENABLE ROW LEVEL SECURITY', tbl);
                    EXECUTE format('ALTER TABLE mod.%I FORCE ROW LEVEL SECURITY', tbl);

                    EXECUTE format('DROP POLICY IF EXISTS p_mod_%1$s_sel ON mod.%1$I', tbl);
                    EXECUTE format('DROP POLICY IF EXISTS p_mod_%1$s_ins ON mod.%1$I', tbl);
                    EXECUTE format('DROP POLICY IF EXISTS p_mod_%1$s_upd ON mod.%1$I', tbl);
                    EXECUTE format('DROP POLICY IF EXISTS p_mod_%1$s_del ON mod.%1$I', tbl);
                    EXECUTE format('DROP POLICY IF EXISTS p_mod_%1$s_maint ON mod.%1$I', tbl);

                    EXECUTE format(
                        'CREATE POLICY p_mod_%1$s_sel ON mod.%1$I AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
                         USING (account_id = (SELECT access.ctx_account_id()))', tbl
                    );
                    EXECUTE format(
                        'CREATE POLICY p_mod_%1$s_ins ON mod.%1$I AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
                         WITH CHECK (account_id = (SELECT access.ctx_account_id()))', tbl
                    );
                    EXECUTE format(
                        'CREATE POLICY p_mod_%1$s_upd ON mod.%1$I AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
                         USING (account_id = (SELECT access.ctx_account_id()))
                         WITH CHECK (account_id = (SELECT access.ctx_account_id()))', tbl
                    );
                    EXECUTE format(
                        'CREATE POLICY p_mod_%1$s_del ON mod.%1$I AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
                         USING (account_id = (SELECT access.ctx_account_id()))', tbl
                    );
                    EXECUTE format(
                        'CREATE POLICY p_mod_%1$s_maint ON mod.%1$I AS PERMISSIVE FOR ALL TO crm_core_maintenance
                         USING (true) WITH CHECK (true)', tbl
                    );
                END LOOP;
            END $$;

            REVOKE ALL ON SCHEMA mod FROM PUBLIC;
            REVOKE ALL ON mod.installed_apps, mod.seeded_artifacts, mod.lifecycle_events FROM PUBLIC;
            GRANT USAGE ON SCHEMA mod TO crm_core_runtime, crm_core_worker, crm_core_maintenance, flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON mod.installed_apps, mod.seeded_artifacts TO crm_core_runtime;
            GRANT SELECT, INSERT ON mod.lifecycle_events TO crm_core_runtime;
            GRANT SELECT, UPDATE ON mod.installed_apps TO crm_core_worker;
            GRANT SELECT, INSERT ON mod.lifecycle_events TO crm_core_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON mod.installed_apps, mod.seeded_artifacts TO crm_core_maintenance;
            GRANT SELECT, MAINTAIN ON mod.lifecycle_events TO crm_core_maintenance;
            GRANT SELECT ON mod.installed_apps, mod.seeded_artifacts, mod.lifecycle_events TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS mod.lifecycle_events;
            DROP TABLE IF EXISTS mod.seeded_artifacts;
            DROP TABLE IF EXISTS mod.installed_apps;
            SQL);
    }
};
