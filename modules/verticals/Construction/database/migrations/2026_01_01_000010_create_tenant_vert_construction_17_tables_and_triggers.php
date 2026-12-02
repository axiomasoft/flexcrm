<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Verticals\Construction\Infrastructure\Eloquent\ConstructionPolicies;
use Illuminate\Support\Facades\DB;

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
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::integer / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('Construction migration requires a PostgreSQL 19 transaction.');
        }

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            CREATE SCHEMA IF NOT EXISTS vert_construction AUTHORIZATION crm_core_migrator;
            SET LOCAL ROLE crm_core_migrator;
            SET LOCAL search_path = pg_catalog, vert_construction, ext, pg_temp;
            REVOKE ALL ON SCHEMA vert_construction FROM PUBLIC;
            GRANT USAGE ON SCHEMA vert_construction TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            SQL);

        $definitions = dirname(__DIR__, 4).'/modules/verticals/Construction/src/Infrastructure/Eloquent/';
        foreach (['tables.sql', 'guards.sql'] as $file) {
            $sql = file_get_contents($definitions.$file);
            if ($sql === false || $sql === '') {
                throw new RuntimeException('Construction schema definitions are unavailable.');
            }
            $db->unprepared($sql);
        }
        foreach (ConstructionPolicies::TABLES as $table) {
            $db->unprepared(ConstructionPolicies::forTable($table));
        }
        $db->unprepared('RESET ROLE');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $connection = $this->getConnection();
        $db = DB::connection($connection);
        $db->unprepared('SET LOCAL ROLE crm_core_migrator');
        $tables = implode(', vert_construction.', ConstructionPolicies::TABLES);
        $db->unprepared('DROP TABLE vert_construction.'.$tables);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION vert_construction.trg_cns_ks_act_lines_guard_fn(),
                vert_construction.trg_cns_ks_acts_guard_fn(),
                vert_construction.trg_cns_estimate_guard_fn(),
                vert_construction.trg_cns_estimate_children_guard_fn(),
                vert_construction.trg_cns_capacity_guard_fn(),
                vert_construction.trg_cns_change_order_guard_fn(),
                vert_construction.check_ks_act_headroom(uuid, uuid, text),
                vert_construction.verify_ks_items_headroom(uuid, text, uuid[]);
            DROP SCHEMA vert_construction;
            SQL);
        $db->unprepared('RESET ROLE');
    }
};
