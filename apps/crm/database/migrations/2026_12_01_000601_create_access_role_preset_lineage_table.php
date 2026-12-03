<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

/**
 * E6.1 — Creates `access.acc_role_preset_lineage` for Three-Way Diff role preset synchronization
 * with strict PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` and 4 InitPlan policies (`S08`, `ADR-N17`).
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
        return 'access';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS access.acc_role_preset_lineage (
                account_id       uuid        NOT NULL,
                role_id          uuid        NOT NULL,
                preset_key       text        NOT NULL,
                last_synced_hash char(64)    NOT NULL,
                customized_keys  jsonb       NOT NULL DEFAULT '[]'::jsonb,
                synced_at        timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (account_id, role_id),
                CONSTRAINT acc_role_preset_lineage_preset_uq UNIQUE (account_id, preset_key),
                CONSTRAINT acc_role_preset_lineage_customized_arr_chk CHECK (pg_catalog.jsonb_typeof(customized_keys) = 'array')
            );
            SQL);

        $rls->forTable('acc_role_preset_lineage')
            ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->applyToTable();

        $db->statement('GRANT SELECT ON TABLE access.acc_role_preset_lineage TO flexcrm_archiver, flexcrm_replicator');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS access.acc_role_preset_lineage');
    }
};
