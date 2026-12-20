<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Sheets\Schema\SheetsSchema;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'files'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'office_files_owner'; }
    protected function targetSchema(): string { return 'files'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        if (app(SchemaHelpers::class)->dbConnection() !== $db || $db->transactionLevel() < 1
            || $db->getDriverName() !== 'pgsql' || (int) $db->scalar("SELECT current_setting('server_version_num')") < 190000) {
            throw new LogicException('Workbook provisioning requires the Files PostgreSQL 19 migration transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO files, ext, pg_temp');
        app(SheetsSchema::class)->create('sheets_workbook_provisions');
        $db->unprepared(<<<'SQL'
            ALTER TABLE files.v_sheets_exchange_jobs
                DROP CONSTRAINT v_sheets_exchange_jobs_kind_check,
                ADD CONSTRAINT v_sheets_exchange_jobs_kind_check CHECK (kind IN ('import', 'import_preview', 'export'));

            REVOKE ALL ON files.v_sheets_workbook_provisions FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE ON files.v_sheets_workbook_provisions TO office_files_runtime, office_files_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON files.v_sheets_workbook_provisions TO office_files_maintenance;
            GRANT SELECT ON files.v_sheets_workbook_provisions TO flexcrm_archiver, flexcrm_replicator;
            ALTER TABLE files.v_sheets_workbook_provisions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.v_sheets_workbook_provisions FORCE ROW LEVEL SECURITY;
            CREATE POLICY p_sheets_provisions_maintenance ON files.v_sheets_workbook_provisions
              FOR ALL TO office_files_maintenance USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
            SQL);
        $predicate = <<<'SQL'
            tenant_id = (SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)
                AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND subject_type = 'org_user'
                AND subject_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                AND EXISTS (SELECT 1 FROM files.v_drives d
                  WHERE d.id::text = target_drive_id AND d.tenant_id = v_sheets_workbook_provisions.tenant_id)
                AND EXISTS (SELECT 1 FROM files.v_nodes n
                  WHERE n.id::text = source_node_id AND n.tenant_id = v_sheets_workbook_provisions.tenant_id)
                AND (parent_node_id IS NULL OR EXISTS (SELECT 1 FROM files.v_nodes p
                  WHERE p.id::text = parent_node_id AND p.drive_id::text = target_drive_id
                  AND p.tenant_id = v_sheets_workbook_provisions.tenant_id))
                AND (source_blob_id IS NULL OR EXISTS (SELECT 1 FROM files.v_blobs b
                  WHERE b.id = source_blob_id AND b.tenant_id = v_sheets_workbook_provisions.tenant_id))
                AND (created_document_id IS NULL OR EXISTS (SELECT 1 FROM files.v_documents doc
                  WHERE doc.id = created_document_id AND doc.node_id::text = created_node_id
                  AND doc.tenant_id = v_sheets_workbook_provisions.tenant_id))
            SQL;
        $relation = 'files.v_sheets_workbook_provisions';
        $roles = 'office_files_runtime, office_files_worker';
        $db->statement("CREATE POLICY p_sheets_provisions_actor_select ON {$relation} FOR SELECT TO {$roles} USING ({$predicate})");
        $db->statement("CREATE POLICY p_sheets_provisions_actor_insert ON {$relation} FOR INSERT TO {$roles} WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_sheets_provisions_actor_update ON {$relation} FOR UPDATE TO {$roles} USING ({$predicate}) WITH CHECK ({$predicate})");
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Keep the journal and outstanding intents available to the next deployment.
    }
};
