<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EditorProTables;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Vaulter\Schema\SchemaHelpers;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        EditorProTables::create($this->connection());
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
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
