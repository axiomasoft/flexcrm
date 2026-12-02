<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationMutationTriggers;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationRevocationFunctions;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationTables;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Vaulter\Collaboration\Schema\CollaborationSchema;
use Vaulter\Collaboration\Schema\StrictRoomSchema;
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
        $db = $this->connection();
        CollaborationTables::create($db, app(CollaborationSchema::class), app(StrictRoomSchema::class));
        foreach (CollaborationTables::TABLES as $table) {
            $relation = 'files.'.$table;
            $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE {$relation} TO office_files_maintenance");
            if ($table === 'v_collaboration_permission_versions') {
                $db->statement("ALTER POLICY p_{$table}_owner ON {$relation} TO office_files_maintenance");
                $ownerScope = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) IS NOT NULL OR (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
                $db->statement("CREATE POLICY p_{$table}_owner_select ON {$relation} AS PERMISSIVE FOR SELECT TO office_files_owner USING ({$ownerScope})");
                $db->statement("CREATE POLICY p_{$table}_owner_insert ON {$relation} AS PERMISSIVE FOR INSERT TO office_files_owner WITH CHECK ({$ownerScope})");
                $db->statement("CREATE POLICY p_{$table}_owner_update ON {$relation} AS PERMISSIVE FOR UPDATE TO office_files_owner USING ({$ownerScope}) WITH CHECK ({$ownerScope})");
                $db->statement("CREATE POLICY p_{$table}_owner_delete ON {$relation} AS PERMISSIVE FOR DELETE TO office_files_owner USING ({$ownerScope})");
            } else {
                $db->statement("ALTER POLICY p_{$table}_system ON {$relation} TO office_files_maintenance");
            }
        }
        CollaborationRevocationFunctions::create($db);
        CollaborationMutationTriggers::create($db);
        $wireSql = (string) preg_replace(
            '/\bCREATE\s+POLICY\s+wire_account_isolation\b.*?;/is',
            '',
            (new WireCommandStore('files', 'files_wire_commands', false))->schemaSql('flexcrm.account_id'),
        );
        $db->unprepared($wireSql);
        $wireScope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)";
        $rls->forTable('files_wire_commands', 'files_wire')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $wireScope,
                insert: $wireScope,
                updateUsing: $wireScope,
                updateCheck: $wireScope,
                delete: $wireScope,
            )
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.files_wire_commands TO flexcrm_archiver, flexcrm_replicator');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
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
