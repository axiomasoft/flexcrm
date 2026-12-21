<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'sites'; }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS sites AUTHORIZATION crm_core_owner;
            REVOKE ALL ON SCHEMA sites FROM PUBLIC;
            GRANT USAGE ON SCHEMA sites TO crm_core_runtime, crm_core_worker, crm_core_maintenance;

            CREATE TABLE sites.sites (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                hostname text COLLATE "C" NOT NULL CHECK (hostname ~ '^[a-z0-9][a-z0-9.-]{1,252}$'),
                domain_claim_id uuid,
                owner_id uuid NOT NULL,
                active_release_id uuid,
                state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'active', 'paused')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, hostname),
                CHECK (state <> 'active' OR (active_release_id IS NOT NULL AND domain_claim_id IS NOT NULL))
            );
            CREATE INDEX sites_company_state_idx ON sites.sites (company_id, state, hostname);

            CREATE TABLE sites.pages (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                editor_id uuid NOT NULL,
                draft_no bigint CHECK (draft_no > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, site_id, id),
                FOREIGN KEY (company_id, site_id) REFERENCES sites.sites (company_id, id)
            );
            CREATE INDEX sites_pages_editor_idx
                ON sites.pages (company_id, site_id, updated_at DESC, id DESC)
                WHERE archived_at IS NULL;

            CREATE TABLE sites.page_versions (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                page_id uuid NOT NULL,
                revision_no bigint NOT NULL CHECK (revision_no > 0),
                title text NOT NULL CHECK (length(btrim(title)) BETWEEN 1 AND 200),
                blocks jsonb NOT NULL CHECK (jsonb_typeof(blocks) = 'array'),
                assets_ref uuid,
                digest bytea NOT NULL CHECK (octet_length(digest) = 32),
                schema_version integer NOT NULL CHECK (schema_version > 0),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, site_id, page_id, revision_no),
                FOREIGN KEY (company_id, site_id, page_id) REFERENCES sites.pages (company_id, site_id, id)
            );

            ALTER TABLE sites.pages
                ADD CONSTRAINT pages_draft_fk
                FOREIGN KEY (company_id, site_id, id, draft_no)
                REFERENCES sites.page_versions (company_id, site_id, page_id, revision_no);

            ALTER TABLE sites.sites ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.sites FORCE ROW LEVEL SECURITY;
            ALTER TABLE sites.pages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.pages FORCE ROW LEVEL SECURITY;
            ALTER TABLE sites.page_versions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.page_versions FORCE ROW LEVEL SECURITY;

            REVOKE ALL ON ALL TABLES IN SCHEMA sites FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON sites.sites, sites.pages TO crm_core_runtime;
            GRANT SELECT, INSERT ON sites.page_versions TO crm_core_runtime;
            GRANT SELECT, UPDATE, DELETE, MAINTAIN ON sites.sites, sites.pages TO crm_core_maintenance;
            GRANT SELECT, DELETE, MAINTAIN ON sites.page_versions TO crm_core_maintenance;
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        foreach (['sites', 'pages', 'page_versions'] as $table) {
            $updatePolicies = $table === 'page_versions'
                ? ''
                : <<<SQL
                CREATE POLICY sites_{$table}_local_update ON sites.{$table}
                    FOR UPDATE TO crm_core_runtime
                    USING (
                        {$scope}
                    )
                    WITH CHECK (
                        {$scope}
                    );
                CREATE POLICY sites_{$table}_system_update ON sites.{$table}
                    AS PERMISSIVE FOR UPDATE TO crm_core_maintenance
                    USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
                    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
                SQL;

            $db->unprepared(<<<SQL
                CREATE POLICY sites_{$table}_local_select ON sites.{$table}
                    FOR SELECT TO crm_core_runtime USING (
                        {$scope}
                    );
                CREATE POLICY sites_{$table}_local_insert ON sites.{$table}
                    FOR INSERT TO crm_core_runtime WITH CHECK (
                        {$scope}
                    );
                CREATE POLICY sites_{$table}_system_select ON sites.{$table}
                    AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                    USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
                CREATE POLICY sites_{$table}_system_insert ON sites.{$table}
                    AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
                {$updatePolicies}
                CREATE POLICY sites_{$table}_system_delete ON sites.{$table}
                    AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                    USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
                SQL);
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Retain Sites revisions during application rollback.');
    }
};
