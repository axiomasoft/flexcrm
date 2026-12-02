<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionPolicies;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'vertical';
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
        return 'vert_construction';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            CREATE SCHEMA IF NOT EXISTS vert_construction AUTHORIZATION crm_core_owner;
            SET LOCAL search_path = pg_catalog, vert_construction, ext, pg_temp;
            REVOKE ALL ON SCHEMA vert_construction FROM PUBLIC;
            GRANT USAGE ON SCHEMA vert_construction TO crm_core_runtime, crm_core_worker, crm_core_maintenance, flexcrm_archiver, flexcrm_replicator;
            SQL);

        $definitions = dirname(__DIR__, 2).'/src/Infrastructure/Eloquent/';
        foreach (['tables.sql', 'guards.sql'] as $file) {
            $sql = file_get_contents($definitions.$file);
            if ($sql === false || $sql === '') {
                throw new RuntimeException('Construction schema definitions are unavailable.');
            }
            $db->unprepared($sql);
        }

        foreach (ConstructionPolicies::TABLES as $table) {
            $db->unprepared(ConstructionPolicies::forTable($table));
            $db->unprepared(<<<SQL
                GRANT MAINTAIN ON TABLE vert_construction.{$table} TO crm_core_maintenance;
                GRANT SELECT ON TABLE vert_construction.{$table} TO flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY p_{$table}_maint ON vert_construction.{$table}
                    AS PERMISSIVE FOR ALL TO crm_core_maintenance
                    USING (true) WITH CHECK (true);
                SQL);
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL search_path = pg_catalog, vert_construction, ext, pg_temp;");
        $tables = implode(', vert_construction.', ConstructionPolicies::TABLES);
        $db->unprepared('DROP TABLE IF EXISTS vert_construction.'.$tables);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS vert_construction.trg_cns_ks_act_lines_guard_fn(),
                vert_construction.trg_cns_ks_acts_guard_fn(),
                vert_construction.trg_cns_estimate_guard_fn(),
                vert_construction.trg_cns_estimate_children_guard_fn(),
                vert_construction.trg_cns_capacity_guard_fn(),
                vert_construction.trg_cns_change_order_guard_fn(),
                vert_construction.check_ks_act_headroom(uuid, uuid, text),
                vert_construction.verify_ks_items_headroom(uuid, text, uuid[]);
            DROP SCHEMA IF EXISTS vert_construction;
            SQL);
    }
};
