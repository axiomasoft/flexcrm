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
            CREATE TABLE sites.releases (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                release_no bigint NOT NULL CHECK (release_no > 0),
                manifest_digest bytea NOT NULL CHECK (octet_length(manifest_digest) = 32),
                author_id uuid NOT NULL,
                published_at timestamptz,
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, site_id, id),
                UNIQUE (company_id, site_id, release_no),
                UNIQUE (company_id, operation_id),
                FOREIGN KEY (company_id, site_id) REFERENCES sites.sites (company_id, id)
            );

            ALTER TABLE sites.sites
                ADD CONSTRAINT sites_active_release_fk
                FOREIGN KEY (company_id, id, active_release_id)
                REFERENCES sites.releases (company_id, site_id, id);

            CREATE TABLE sites.release_pages (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                release_id uuid NOT NULL,
                path text COLLATE "C" NOT NULL CHECK (length(path) BETWEEN 1 AND 1024 AND left(path, 1) = '/'),
                page_id uuid NOT NULL,
                revision_no bigint NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, site_id, release_id, id, page_id, revision_no),
                UNIQUE (company_id, site_id, release_id, path),
                FOREIGN KEY (company_id, site_id, release_id) REFERENCES sites.releases (company_id, site_id, id),
                FOREIGN KEY (company_id, site_id, page_id, revision_no) REFERENCES sites.page_versions (company_id, site_id, page_id, revision_no)
            );

            CREATE INDEX release_pages_version_idx
                ON sites.release_pages (company_id, site_id, page_id, revision_no);

            ALTER TABLE sites.releases ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.releases FORCE ROW LEVEL SECURITY;
            ALTER TABLE sites.release_pages ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.release_pages FORCE ROW LEVEL SECURITY;

            REVOKE ALL ON TABLE sites.releases, sites.release_pages
                FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT, UPDATE ON sites.releases TO crm_core_runtime, crm_core_worker;
            GRANT SELECT, INSERT ON sites.release_pages TO crm_core_runtime, crm_core_worker;
            GRANT SELECT, UPDATE ON sites.sites TO crm_core_worker;
            GRANT SELECT ON sites.pages, sites.page_versions TO crm_core_worker;
            GRANT SELECT, UPDATE, DELETE, MAINTAIN ON sites.releases TO crm_core_maintenance;
            GRANT SELECT, DELETE, MAINTAIN ON sites.release_pages TO crm_core_maintenance;
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        foreach (['releases', 'release_pages'] as $table) {
            $updatePolicies = $table === 'release_pages'
                ? ''
                : <<<SQL
                CREATE POLICY sites_{$table}_local_update ON sites.{$table}
                    FOR UPDATE TO crm_core_runtime, crm_core_worker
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
                    FOR SELECT TO crm_core_runtime, crm_core_worker USING (
                        {$scope}
                    );
                CREATE POLICY sites_{$table}_local_insert ON sites.{$table}
                    FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK (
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
        throw new LogicException('Retain Sites releases during application rollback.');
    }
};
