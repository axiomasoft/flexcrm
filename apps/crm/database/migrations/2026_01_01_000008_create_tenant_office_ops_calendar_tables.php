<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

    private const array TABLES = [
        'cal_calendars', 'cal_calendar_shares', 'cal_booking_types', 'cal_events',
        'cal_event_overrides', 'cal_event_instances', 'cal_attendees', 'cal_reminders',
        'cal_resources', 'cal_resource_bookings', 'cal_sync_connections', 'cal_sync_event_map',
        'cal_calendar_changes', 'cal_sync_outbound_intents', 'cal_booking_consents', 'cal_booking_holds',
    ];


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $connection = $this->getConnection();
        $db = DB::connection($connection);
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::integer / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('Calendar migration requires a PostgreSQL 19 transaction.');
        }

        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            DO $$
            BEGIN
                IF pg_catalog.to_regnamespace('office_ops') IS NULL THEN
                    CREATE SCHEMA office_ops AUTHORIZATION crm_core_owner;
                END IF;
            END;
            $$;
            SET LOCAL ROLE crm_core_owner;
            SET LOCAL search_path = office_ops, ext, pg_temp;
            REVOKE ALL ON SCHEMA office_ops FROM PUBLIC;
            GRANT USAGE ON SCHEMA office_ops TO crm_core_runtime, crm_core_worker,
                crm_core_migrator, crm_core_maintenance, org_tree_reader;
            SQL);

        foreach (self::TABLES as $table) {
            Schema::connection($connection)->create('office_ops.'.$table, static function (Blueprint $blueprint): void {
                $blueprint->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
                $blueprint->uuid('company_id');
                $blueprint->timestampTz('created_at')->useCurrent();
                $blueprint->unique(['company_id', 'id']);
            });
            $db->unprepared($this->rowPolicies($table));
        }

        $ddl = file_get_contents(dirname(__DIR__, 4).'/modules/crm/Calendar/src/Infrastructure/Eloquent/calendar-tables.sql');
        if ($ddl === false) {
            throw new RuntimeException('Calendar schema definitions are unavailable.');
        }
        $db->unprepared($ddl);

        $privileged = $db->scalar("SELECT pg_catalog.pg_has_role(session_user, 'org_tree_reader', 'SET')", [], false) === true;
        if ($privileged) {
            $db->unprepared('GRANT CREATE ON SCHEMA office_ops TO org_tree_reader; SET LOCAL ROLE org_tree_reader');
        }
        // Fleet migrations use the runtime's already admitted company and its normal RLS policy.
        $security = $privileged ? 'DEFINER' : 'INVOKER';
        $db->unprepared(<<<SQL
            CREATE FUNCTION office_ops.resolve_public_booking_token(p_token text)
            RETURNS TABLE (booking_type_id uuid, company_id uuid)
            LANGUAGE sql STABLE SECURITY {$security}
            SET search_path = pg_catalog, office_ops, pg_temp
            AS \$function\$
                SELECT b.id, b.company_id
                FROM office_ops.cal_booking_types AS b
                WHERE p_token ~ '^[0-9a-f]{64}$' AND b.is_public
                  AND b.company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                  AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL
                  AND b.public_token = pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(p_token, 'UTF8')), 'hex')
            \$function\$;
            REVOKE ALL ON FUNCTION office_ops.resolve_public_booking_token(text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION office_ops.resolve_public_booking_token(text) TO crm_core_runtime;
            SQL);
        if ($privileged) {
            $db->unprepared('SET LOCAL ROLE crm_core_owner; REVOKE CREATE ON SCHEMA office_ops FROM org_tree_reader');
        }
        $db->unprepared('RESET ROLE');
    }

    private function rowPolicies(string $table): string
    {
        $bound = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $active = "company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $roles = 'crm_core_runtime, crm_core_worker';
        $name = 'office_ops.'.$table;

        return <<<SQL
            ALTER TABLE {$name} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$name} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON {$name} FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON {$name} TO {$roles}, crm_core_migrator;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON {$name} TO crm_core_maintenance;
            CREATE POLICY p_{$table}_select ON {$name} FOR SELECT TO {$roles} USING ({$bound} AND {$visible});
            CREATE POLICY p_{$table}_insert ON {$name} FOR INSERT TO {$roles} WITH CHECK ({$bound} AND {$active} AND {$visible});
            CREATE POLICY p_{$table}_update ON {$name} FOR UPDATE TO {$roles}
                USING ({$bound} AND {$active} AND {$visible}) WITH CHECK ({$bound} AND {$active} AND {$visible});
            CREATE POLICY p_{$table}_delete ON {$name} FOR DELETE TO {$roles} USING ({$bound} AND {$active} AND {$visible});
            CREATE POLICY p_{$table}_system ON {$name} AS PERMISSIVE FOR ALL TO crm_core_maintenance
                USING ({$system}) WITH CHECK ({$system});
            SQL;
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $connection = $this->getConnection();
        $db = DB::connection($connection);
        $db->unprepared('SET LOCAL ROLE crm_core_owner');
        $definer = $db->scalar(
            "SELECT prosecdef FROM pg_catalog.pg_proc WHERE oid = 'office_ops.resolve_public_booking_token(text)'::regprocedure",
            [], false,
        );
        if ($definer === true) {
            $db->unprepared('SET LOCAL ROLE org_tree_reader');
        }
        $db->unprepared('DROP FUNCTION office_ops.resolve_public_booking_token(text); SET LOCAL ROLE crm_core_owner');
        $tables = implode(', office_ops.', self::TABLES);
        $db->unprepared("DROP TABLE office_ops.{$tables}; RESET ROLE");
    }
};
