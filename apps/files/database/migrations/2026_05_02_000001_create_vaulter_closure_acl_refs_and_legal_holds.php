<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\AclProjectionSchema;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\LegalHoldSchema;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\NodeClosureSchema;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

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
        NodeClosureSchema::create($db);
        AclProjectionSchema::create($db);
        LegalHoldSchema::create($db);

        $this->protect($db, 'v_node_ancestors', 'tenant_id', 'office_files_runtime, office_files_worker');
        foreach (AclProjectionSchema::TABLES as $table) {
            $this->protect($db, $table, 'company_id', 'office_files_worker');
        }
        $this->protect($db, 'doc_legal_holds', 'company_id', 'office_files_runtime, office_files_worker', insertOnly: true);
        LegalHoldSchema::createLifecycle($db);

        $db->statement('SET LOCAL ROLE office_files_migrator');
        $db->statement("SET LOCAL flexcrm.company_mode = 'system'");
        NodeClosureSchema::backfill($db);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        LegalHoldSchema::drop($db);
        $db->statement('DROP TRIGGER trg_guard_entity_acl_epoch ON files.v_drives');
        $db->statement('DROP FUNCTION files.trg_guard_entity_acl_epoch()');
        $db->statement('ALTER TABLE files.v_drives DROP COLUMN acl_sync_epoch');
        foreach (array_reverse(AclProjectionSchema::TABLES) as $table) {
            $db->statement("DROP TABLE files.{$table}");
        }
        NodeClosureSchema::drop($db);
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql' || $db->transactionLevel() < 1
            || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Vault ACL changes require a PostgreSQL 19 migration transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO pg_catalog, files, ext, pg_temp');

        return $db;
    }

    private function protect(Connection $db, string $table, string $column, string $writers, bool $insertOnly = false): void
    {
        $relation = 'files.'.$table;
        $readers = 'office_files_runtime, office_files_worker';
        $systemRoles = 'office_files_maintenance, office_files_migrator';
        $read = "{$column} = ANY (((SELECT NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')))::uuid[])";
        $write = "{$column} = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        if ($column === 'tenant_id') {
            $dual = " AND {$column} = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)";
            $read .= $dual;
            $write .= $dual;
        }

        $db->statement("REVOKE ALL ON {$relation} FROM PUBLIC, {$readers}, {$systemRoles}");
        $db->statement("GRANT SELECT ON {$relation} TO {$readers}, {$systemRoles}, flexcrm_archiver, flexcrm_replicator");
        $db->statement("GRANT INSERT ON {$relation} TO {$writers}, {$systemRoles}");
        $db->statement("ALTER TABLE {$relation} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$relation} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY p_{$table}_select ON {$relation} FOR SELECT TO {$readers} USING ({$read})");
        $db->statement("CREATE POLICY p_{$table}_insert ON {$relation} FOR INSERT TO {$writers} WITH CHECK ({$write})");
        if (!$insertOnly) {
            $db->statement("GRANT UPDATE, DELETE ON {$relation} TO {$writers}, {$systemRoles}");
            $db->statement("CREATE POLICY p_{$table}_update ON {$relation} FOR UPDATE TO {$writers} USING ({$write}) WITH CHECK ({$write})");
            $db->statement("CREATE POLICY p_{$table}_delete ON {$relation} FOR DELETE TO {$writers} USING ({$write})");
        }
        $condition = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->statement("CREATE POLICY p_{$table}_system ON {$relation} FOR ALL TO {$systemRoles} USING ({$condition}) WITH CHECK ({$condition})");
    }
};
