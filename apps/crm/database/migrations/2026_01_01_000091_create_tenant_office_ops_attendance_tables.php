<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\Attendance\Infrastructure\ProductionCalendarSeeder2026_2027;
use Illuminate\Support\Facades\DB;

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
        return 'office_ops';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    private const TABLES = [
        'att_production_calendar_years', 'att_production_calendar_days', 'att_work_schedules',
        'att_schedule_assignments', 'att_day_sessions', 'att_day_pauses', 'att_correction_requests',
        'att_absences', 'att_timesheet_daily', 'att_timesheet_daily_codes', 'att_timesheet_locks',
        'att_payroll_export_batches', 'att_overtime_ytd_ledger', 'att_task_timelog_summaries',
        'att_tenant_compliance_settings', 'att_employee_lna_acks',
    ];


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::integer / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('Attendance migration requires a PostgreSQL 19 transaction.');
        }

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE crm_core_owner;
            SET LOCAL search_path = pg_catalog, office_ops, ext, pg_temp;
            SQL);
        $ddl = file_get_contents(dirname(__DIR__, 4).'/modules/crm/Attendance/src/Infrastructure/Eloquent/attendance-tables.sql');
        if ($ddl === false || $ddl === '') {
            throw new RuntimeException('Attendance schema definitions are unavailable.');
        }
        $db->unprepared($ddl);
        (new ProductionCalendarSeeder2026_2027())->seed($db);
        foreach (self::TABLES as $table) {
            $db->unprepared($this->rowPolicies($table));
        }
        $db->unprepared('RESET ROLE');
    }

    private function rowPolicies(string $table): string
    {
        $bound = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $active = "company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $mode = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true))";
        $read = "{$bound} AND {$visible}";
        $write = "{$bound} AND {$active} AND {$visible}";
        if (str_starts_with($table, 'att_production_calendar_')) {
            $read = "{$bound} AND (company_id IS NULL OR {$visible})";
            $write = "{$bound} AND (({$active} AND {$visible}) OR (company_id IS NULL AND {$mode} = 'holding_all'))";
        }
        $roles = 'crm_core_runtime, crm_core_worker';
        $name = 'office_ops.'.$table;

        return <<<SQL
            ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$name} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON {$name} FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON {$name} TO {$roles}, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON {$name} TO crm_core_maintenance;
            REVOKE TRUNCATE ON {$name} FROM {$roles}, crm_core_migrator, crm_core_maintenance;
            CREATE INDEX idx_{$table}_company ON {$name} (company_id);
            CREATE POLICY p_{$table}_select ON {$name} FOR SELECT TO {$roles} USING ({$read});
            CREATE POLICY p_{$table}_insert ON {$name} FOR INSERT TO {$roles} WITH CHECK ({$write});
            CREATE POLICY p_{$table}_update ON {$name} FOR UPDATE TO {$roles} USING ({$write}) WITH CHECK ({$write});
            CREATE POLICY p_{$table}_delete ON {$name} FOR DELETE TO {$roles} USING ({$write});
            CREATE POLICY p_{$table}_system ON {$name} AS PERMISSIVE FOR ALL TO crm_core_maintenance
                USING ({$mode} = 'system') WITH CHECK ({$mode} = 'system');
            SQL;
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $connection = $this->getConnection();
        $db = DB::connection($connection);
        $db->unprepared('SET LOCAL ROLE crm_core_owner');
        $tables = implode(', office_ops.', self::TABLES);
        $db->unprepared("DROP TABLE office_ops.{$tables}; DROP FUNCTION office_ops.att_require_session_transition(); RESET ROLE");
    }
};
