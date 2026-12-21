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
            CREATE TABLE sites.form_versions (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                page_id uuid NOT NULL,
                revision_no bigint NOT NULL,
                block_key text NOT NULL CHECK (length(block_key) BETWEEN 1 AND 96),
                mapping jsonb NOT NULL CHECK (jsonb_typeof(mapping) = 'object'),
                consent_revision_id uuid,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, site_id, page_id, revision_no, id),
                UNIQUE (company_id, site_id, page_id, revision_no, block_key),
                FOREIGN KEY (company_id, site_id, page_id, revision_no)
                    REFERENCES sites.page_versions (company_id, site_id, page_id, revision_no)
            );

            CREATE TABLE sites.submissions (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                release_id uuid NOT NULL,
                release_page_id uuid NOT NULL,
                page_id uuid NOT NULL,
                revision_no bigint NOT NULL,
                form_version_id uuid NOT NULL,
                operation_id uuid NOT NULL,
                payload_ref uuid,
                payload_digest bytea NOT NULL CHECK (octet_length(payload_digest) = 32),
                request_id uuid,
                state text NOT NULL DEFAULT 'accepted' CHECK (state IN ('accepted', 'linked', 'rejected', 'uncertain')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, form_version_id, operation_id),
                FOREIGN KEY (company_id, site_id, release_id, release_page_id, page_id, revision_no)
                    REFERENCES sites.release_pages (company_id, site_id, release_id, id, page_id, revision_no),
                FOREIGN KEY (company_id, site_id, page_id, revision_no, form_version_id)
                    REFERENCES sites.form_versions (company_id, site_id, page_id, revision_no, id),
                CHECK ((state = 'linked') = (request_id IS NOT NULL))
            );

            CREATE INDEX submissions_reconcile_idx
                ON sites.submissions (company_id, state, created_at, id)
                WHERE state IN ('accepted', 'uncertain');

            ALTER TABLE sites.form_versions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.form_versions FORCE ROW LEVEL SECURITY;
            ALTER TABLE sites.submissions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.submissions FORCE ROW LEVEL SECURITY;

            REVOKE ALL ON TABLE sites.form_versions, sites.submissions
                FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT ON sites.form_versions TO crm_core_runtime, crm_core_worker;
            GRANT SELECT, INSERT, UPDATE ON sites.submissions TO crm_core_runtime, crm_core_worker;
            GRANT SELECT, DELETE, MAINTAIN ON sites.form_versions TO crm_core_maintenance;
            GRANT SELECT, UPDATE, DELETE, MAINTAIN ON sites.submissions TO crm_core_maintenance;
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        foreach (['form_versions', 'submissions'] as $table) {
            $updatePolicies = $table === 'form_versions'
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
        throw new LogicException('Retain Sites form versions and submissions during application rollback.');
    }
};
