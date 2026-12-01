<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema\SheetProjectionReadyTrigger;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema\SheetTables;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Sheets\Schema\SheetsSchema;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        $db = $this->connection();
        SheetTables::create($db, app(SheetsSchema::class));
        SheetProjectionReadyTrigger::create($db);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = $this->connection();
        SheetProjectionReadyTrigger::drop($db);
        foreach (array_reverse(SheetTables::TABLES) as $table) {
            $db->statement("DROP TABLE files.{$table}");
        }
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if (app(SchemaHelpers::class)->dbConnection() !== $db || $db->getDriverName() !== 'pgsql'
            || $db->transactionLevel() < 1 || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Workbook schema changes require a shared PostgreSQL 19 migration transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO files, ext, pg_temp');

        return $db;
    }
};
