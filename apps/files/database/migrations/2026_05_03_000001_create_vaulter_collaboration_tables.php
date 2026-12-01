<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationMutationTriggers;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationRevocationFunctions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationTables;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Vaulter\Collaboration\Schema\CollaborationSchema;
use Vaulter\Collaboration\Schema\StrictRoomSchema;
use Vaulter\Schema\SchemaHelpers;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        $db = $this->connection();
        CollaborationTables::create($db, app(CollaborationSchema::class), app(StrictRoomSchema::class));
        CollaborationRevocationFunctions::create($db);
        CollaborationMutationTriggers::create($db);
        $db->unprepared(new WireCommandStore('files', 'files_wire_commands', false)->schemaSql('flexcrm.account_id'));
        $db->statement('REVOKE ALL ON files.files_wire_commands FROM PUBLIC');
        $db->statement('GRANT SELECT, INSERT, UPDATE ON files.files_wire_commands TO office_files_runtime, office_files_worker');
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = $this->connection();
        $db->statement('DROP TABLE files.files_wire_commands');
        CollaborationMutationTriggers::drop($db);
        CollaborationRevocationFunctions::drop($db);
        foreach (array_reverse(CollaborationTables::TABLES) as $table) {
            $db->statement("DROP TABLE files.{$table}");
        }
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if (app(SchemaHelpers::class)->dbConnection() !== $db || $db->getDriverName() !== 'pgsql'
            || $db->transactionLevel() < 1 || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Collaboration migrations require a shared PostgreSQL 19 transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO files, ext, pg_temp');

        return $db;
    }
};
