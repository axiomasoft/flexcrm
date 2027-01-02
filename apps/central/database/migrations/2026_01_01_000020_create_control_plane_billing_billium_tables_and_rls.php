<?php

declare(strict_types=1);

use Flex\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Provision the control-plane `billing` schema and role boundaries.
 *
 * The archived embedded PHP Billium SDK tables have been retired; FlexCRM now
 * communicates with standalone Rust Billium exclusively via `billium/laravel`
 * HTTP APIs. Downstream FlexCRM-owned migrations (`000021+`) place their own
 * tables (`cp_tax_seller_profiles`, `cmz_*`, `billium_ar_invoices`) here.
 */
final class CreateControlPlaneBillingBilliumTablesAndRls extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS billing AUTHORIZATION cp_owner;
            REVOKE ALL ON SCHEMA billing FROM PUBLIC;
            GRANT USAGE ON SCHEMA billing TO cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON TABLES FROM PUBLIC, cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON SEQUENCES FROM PUBLIC, cp_runtime, cp_worker, cp_maintenance;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA billing
                REVOKE ALL ON FUNCTIONS FROM cp_runtime, cp_worker, cp_maintenance;
            SQL);
        if ($db->scalar("SELECT pg_catalog.pg_get_userbyid(nspowner) = 'cp_owner' FROM pg_catalog.pg_namespace WHERE nspname = 'billing'") !== true) {
            throw new RuntimeException('Billing schema installation requires cp_owner ownership.');
        }
    }

    public function down(): void
    {
        $connection = $this->getConnection() ?? 'control_plane';
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        $this->enter($db);
        $db->statement('DROP SCHEMA IF EXISTS billing');
    }

    private function enter(Connection $db): void
    {
        if ($db->pretending() || $db->transactionLevel() !== 1 || $db->getDriverName() !== 'pgsql'
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
                    AND session_user = 'cp_migrator'
                    AND pg_catalog.pg_has_role(session_user, 'cp_owner', 'MEMBER')
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                SQL, [$db->getDatabaseName()], false) !== true) {
            throw new RuntimeException('Billing schema changes require a root PostgreSQL 19 control-plane migration as cp_migrator.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = billing, ext, pg_temp;
            SQL);
    }
}
