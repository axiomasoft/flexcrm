<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EditorProTables;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Vaulter\Schema\SchemaHelpers;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'files';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'office_files_owner';
    }

    protected function targetSchema(): string
    {
        return 'files';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $conn = $this->connection();
        EditorProTables::create($conn);
        foreach (array_keys(EditorProTables::PARENTS) as $table) {
            $conn->statement("GRANT MAINTAIN ON TABLE files.{$table} TO office_files_maintenance");
            $conn->statement("ALTER POLICY p_editor_system ON files.{$table} TO office_files_maintenance");
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        EditorProTables::drop($this->connection());
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if (app(SchemaHelpers::class)->dbConnection() !== $db || $db->getDriverName() !== 'pgsql'
            || $db->transactionLevel() < 1 || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Editor Pro requires a PostgreSQL 19 Files migration transaction.');
        }

        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO files, ext, pg_temp');

        return $db;
    }
};
