<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterCoreTables;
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

    private const COMPANY = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
    private const TENANT = "(SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)";
    private const SYSTEM_MODE = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
    private const DENY_RUNTIME = "false AND (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')) IS NOT NULL";


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->connection();
        $db->statement('DO $$ BEGIN IF pg_catalog.to_regnamespace(\'files\') IS NULL THEN CREATE SCHEMA files AUTHORIZATION office_files_owner; END IF; END $$');
        $db->statement('REVOKE ALL ON SCHEMA files FROM PUBLIC');
        $db->statement('GRANT USAGE ON SCHEMA files TO office_files_runtime, office_files_worker, office_files_maintenance, flexcrm_archiver, flexcrm_replicator');
        $db->statement('GRANT USAGE, CREATE ON SCHEMA files TO office_files_owner, office_files_migrator');
        $db->statement('ALTER DEFAULT PRIVILEGES IN SCHEMA files REVOKE ALL ON TABLES FROM PUBLIC');
        $db->statement('ALTER DEFAULT PRIVILEGES IN SCHEMA files REVOKE ALL ON SEQUENCES FROM PUBLIC');

        foreach (VaulterCoreTables::GROUPS as $builder => $tables) {
            $schema = app($builder);
            foreach ($tables as $table) {
                $schema->create(substr($table, 2));
            }
        }

        $db->statement('ALTER TABLE files.v_nodes ADD CONSTRAINT chk_v_nodes_no_self_parent CHECK (parent_id IS NULL OR parent_id <> id)');
        $db->statement('ALTER TABLE files.v_blobs ADD CONSTRAINT chk_v_blobs_key_pair CHECK ((wrapped_dek IS NULL) = (encryption_key_id IS NULL))');
        $db->statement('ALTER TABLE files.v_idempotency_keys ADD COLUMN IF NOT EXISTS request_hash_v2 char(64)');
        $db->statement("ALTER TABLE files.v_idempotency_keys ALTER COLUMN tenant_id TYPE uuid USING NULLIF(tenant_id, '')::uuid");

        foreach (VaulterCoreTables::GROUPS as $tables) {
            foreach ($tables as $table) {
                $this->protect($db, $table);
            }
        }
        $db->statement('REVOKE ALL ON SEQUENCE files.v_outbox_outbox_seq_seq FROM PUBLIC');
        $db->statement('GRANT USAGE, SELECT ON SEQUENCE files.v_outbox_outbox_seq_seq TO office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator');
        $db->statement('GRANT SELECT ON SEQUENCE files.v_outbox_outbox_seq_seq TO flexcrm_archiver, flexcrm_replicator');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        $db->statement('ALTER TABLE files.v_documents DROP CONSTRAINT IF EXISTS v_documents_head_fk');
        $db->statement('ALTER TABLE files.v_files DROP CONSTRAINT IF EXISTS v_files_head_fk');
        foreach (array_reverse(VaulterCoreTables::GROUPS) as $tables) {
            foreach (array_reverse($tables) as $table) {
                $db->statement("DROP TABLE IF EXISTS files.{$table}");
            }
        }
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if (app(SchemaHelpers::class)->dbConnection() !== $db || $db->getDriverName() !== 'pgsql'
            || $db->transactionLevel() < 1 || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Vaulter schema changes require a shared PostgreSQL 19 migration transaction.');
        }
        if ($db->scalar("SELECT pg_catalog.to_regrole('office_files_owner')") !== null) {
            $db->statement('SET LOCAL ROLE office_files_owner');
        }
        $db->statement('SET LOCAL search_path TO files, ext, pg_temp');

        return $db;
    }

    private function protect(Connection $db, string $table): void
    {
        $qualified = 'files.'.$table;
        $predicate = "{$table}.tenant_id = ".self::TENANT.' AND '.self::TENANT.' = '.self::COMPANY;
        $parents = VaulterCoreTables::PARENTS[$table] ?? [];
        // Owner-linked rows keep an explicit scope column for the chassis SQL guard.
        if (isset(VaulterCoreTables::PARENTS[$table])) {
            $db->statement("ALTER TABLE {$qualified} ADD COLUMN tenant_id uuid DEFAULT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid");
        }
        foreach ($parents as [$foreignKey, $parent, $key]) {
            $predicate .= " AND EXISTS (SELECT 1 FROM files.{$parent} owner_row WHERE owner_row.{$key} = {$table}.{$foreignKey} AND owner_row.tenant_id = ".self::TENANT.')';
        }
        $maintenanceOnly = $table === 'v_outbox_consumers';
        if (!$maintenanceOnly) {
            $db->statement("ALTER TABLE {$qualified} ALTER COLUMN tenant_id SET NOT NULL");
        }
        $db->statement("REVOKE ALL ON {$qualified} FROM PUBLIC");
        $db->statement("GRANT SELECT ON {$qualified} TO flexcrm_archiver, flexcrm_replicator");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$qualified} TO office_files_migrator");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE {$qualified} TO office_files_maintenance");
        $db->statement("ALTER TABLE {$qualified} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$qualified} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY p_{$table}_system ON {$qualified} AS PERMISSIVE FOR ALL TO office_files_maintenance USING (".self::SYSTEM_MODE.') WITH CHECK ('.self::SYSTEM_MODE.')');
        if ($table === 'v_nodes') {
            $db->statement("CREATE POLICY p_v_nodes_owner_select ON {$qualified} AS PERMISSIVE FOR SELECT TO office_files_owner USING (".self::SYSTEM_MODE.')');
        }
        $roles = 'office_files_runtime, office_files_worker';
        if ($maintenanceOnly) {
            $db->statement("REVOKE ALL ON {$qualified} FROM {$roles}");
            $db->statement("CREATE POLICY p_{$table}_select ON {$qualified} FOR SELECT TO {$roles} USING (".self::DENY_RUNTIME.')');
            $db->statement("CREATE POLICY p_{$table}_insert ON {$qualified} FOR INSERT TO {$roles} WITH CHECK (".self::DENY_RUNTIME.')');
            $db->statement("CREATE POLICY p_{$table}_update ON {$qualified} FOR UPDATE TO {$roles} USING (".self::DENY_RUNTIME.') WITH CHECK ('.self::DENY_RUNTIME.')');
            $db->statement("CREATE POLICY p_{$table}_delete ON {$qualified} FOR DELETE TO {$roles} USING (".self::DENY_RUNTIME.')');

            return;
        }
        $db->statement("CREATE POLICY p_{$table}_select ON {$qualified} FOR SELECT TO {$roles} USING ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_insert ON {$qualified} FOR INSERT TO {$roles} WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_update ON {$qualified} FOR UPDATE TO {$roles} USING ({$predicate}) WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_delete ON {$qualified} FOR DELETE TO {$roles} USING ({$predicate})");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$qualified} TO {$roles}");
    }
};
