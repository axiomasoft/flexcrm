<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant_direct';

    public function up(): void
    {
        $this->change('GRANT INSERT, UPDATE ON org.org_entitlement_cache TO crm_core_runtime');
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $this->change('REVOKE INSERT, UPDATE ON org.org_entitlement_cache FROM crm_core_runtime');
    }

    private function change(string $statement): void
    {
        $db = DB::connection($this->getConnection());
        if (!$db->pretending() && ($db->transactionLevel() === 0 || $db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND pg_catalog.to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('Entitlement cache grants require a PostgreSQL 19 tenant migration transaction.');
        }
        $db->unprepared('SET LOCAL ROLE crm_core_owner');
        $db->unprepared($statement);
        $db->unprepared('RESET ROLE');
    }
};
