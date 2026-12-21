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
            CREATE TABLE sites.store_bindings (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                site_id uuid NOT NULL,
                release_id uuid NOT NULL,
                store_id uuid NOT NULL,
                price_channel_id uuid NOT NULL,
                fulfillment_ref text NOT NULL,
                configuration jsonb NOT NULL DEFAULT '{}'::jsonb CHECK (
                    jsonb_typeof(configuration) = 'object'
                    AND (NOT (configuration ? 'deliveryMethods') OR jsonb_typeof(configuration->'deliveryMethods') = 'array')
                    AND (NOT (configuration ? 'paymentRestrictions') OR jsonb_typeof(configuration->'paymentRestrictions') = 'object')
                ),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, site_id, release_id),
                FOREIGN KEY (company_id, site_id, release_id) REFERENCES sites.releases (company_id, site_id, id)
            );

            CREATE INDEX store_bindings_store_idx
                ON sites.store_bindings (company_id, store_id, site_id);

            ALTER TABLE sites.store_bindings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sites.store_bindings FORCE ROW LEVEL SECURITY;

            REVOKE ALL ON TABLE sites.store_bindings
                FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT ON sites.store_bindings TO crm_core_runtime, crm_core_worker;
            GRANT SELECT, DELETE, MAINTAIN ON sites.store_bindings TO crm_core_maintenance;
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            SQL;

        $db->unprepared(<<<SQL
            CREATE POLICY sites_store_bindings_local_select ON sites.store_bindings
                FOR SELECT TO crm_core_runtime, crm_core_worker USING (
                    {$scope}
                );
            CREATE POLICY sites_sites_worker_select ON sites.sites
                FOR SELECT TO crm_core_worker USING (
                    {$scope}
                );
            CREATE POLICY sites_store_bindings_local_insert ON sites.store_bindings
                FOR INSERT TO crm_core_runtime, crm_core_worker WITH CHECK (
                    {$scope}
                );
            CREATE POLICY sites_store_bindings_system_select ON sites.store_bindings
                AS PERMISSIVE FOR SELECT TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY sites_store_bindings_system_insert ON sites.store_bindings
                AS PERMISSIVE FOR INSERT TO crm_core_maintenance
                WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            CREATE POLICY sites_store_bindings_system_delete ON sites.store_bindings
                AS PERMISSIVE FOR DELETE TO crm_core_maintenance
                USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Retain Sites store_bindings during application rollback.');
    }
};
