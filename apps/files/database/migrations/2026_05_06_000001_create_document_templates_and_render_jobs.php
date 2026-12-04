<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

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
        $this->prepareMigrationTransaction($db);
        $rls = new RlsPolicyBuilder($db, 'files');

        $db->unprepared(<<<'SQL'
            CREATE TABLE files.doc_templates (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                code text NOT NULL,
                title text NOT NULL,
                engine text NOT NULL CHECK (engine IN ('typst_system','ooxml_declarative','tiptap_typst')),
                entity_scope text NOT NULL,
                is_system boolean NOT NULL DEFAULT false,
                is_active boolean NOT NULL DEFAULT true,
                active_version_id uuid,
                created_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT statement_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT statement_timestamp(),
                UNIQUE (company_id, code),
                UNIQUE (company_id, id)
            );
            CREATE INDEX doc_templates_entity_scope ON files.doc_templates (company_id, entity_scope, is_active);

            CREATE TABLE files.doc_template_versions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                template_id uuid NOT NULL,
                version_no integer NOT NULL CHECK (version_no > 0),
                source_node_id uuid NOT NULL,
                source_revision_id uuid NOT NULL,
                source_blob_sha256 char(64) NOT NULL CHECK (source_blob_sha256 ~ '^[0-9a-f]{64}$'),
                schema_variables jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(schema_variables) = 'array'),
                sanitizer_report jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(sanitizer_report) = 'object'),
                created_by_user_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT statement_timestamp(),
                UNIQUE (company_id, template_id, version_no),
                UNIQUE (company_id, template_id, id),
                FOREIGN KEY (company_id, template_id) REFERENCES files.doc_templates (company_id, id) ON DELETE CASCADE
            );
            ALTER TABLE files.doc_templates ADD FOREIGN KEY (company_id, id, active_version_id)
                REFERENCES files.doc_template_versions (company_id, template_id, id)
                ON DELETE SET NULL (active_version_id) DEFERRABLE INITIALLY DEFERRED;

            CREATE TABLE files.doc_render_jobs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                template_id uuid NOT NULL,
                template_version_id uuid NOT NULL,
                idempotency_key varchar(96) NOT NULL CHECK (idempotency_key ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
                request_fingerprint char(64) NOT NULL,
                target_drive_id uuid NOT NULL,
                target_folder_node_id uuid NOT NULL,
                output_format text NOT NULL CHECK (output_format IN ('docx','pdf','pdf_a2b')),
                status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','rendering','completed','failed')),
                source_entity_type text,
                source_entity_id uuid,
                legal_hold_policy_json jsonb CHECK (
                    legal_hold_policy_json IS NULL
                    OR coalesce(jsonb_typeof(legal_hold_policy_json->'required') = 'boolean', false)),
                data_snapshot_jcs jsonb NOT NULL CHECK (jsonb_typeof(data_snapshot_jcs) = 'object'),
                data_snapshot_sha256 char(64) NOT NULL CHECK (data_snapshot_sha256 ~ '^[0-9a-f]{64}$'),
                output_node_id uuid,
                output_revision_id uuid,
                output_blob_ref text,
                output_sha256 char(64) CHECK (output_sha256 ~ '^[0-9a-f]{64}$'),
                output_size_bytes bigint CHECK (output_size_bytes > 0),
                output_legal_hold_id uuid REFERENCES files.doc_legal_holds (id),
                requested_by_user_id uuid NOT NULL,
                requested_active_role uuid NOT NULL,
                traceparent text,
                lease_token uuid,
                lease_until timestamptz,
                error_code text,
                error_detail text,
                started_at timestamptz,
                finished_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT statement_timestamp(),
                UNIQUE (company_id, idempotency_key),
                FOREIGN KEY (company_id, template_id, template_version_id)
                    REFERENCES files.doc_template_versions (company_id, template_id, id),
                CHECK ((source_entity_type IS NULL) = (source_entity_id IS NULL)),
                CHECK ((status = 'rendering') = (lease_token IS NOT NULL AND lease_until IS NOT NULL)),
                CHECK (status <> 'completed' OR (
                    output_node_id IS NOT NULL AND output_revision_id IS NOT NULL AND output_blob_ref IS NOT NULL
                    AND output_sha256 IS NOT NULL AND output_size_bytes IS NOT NULL
                    AND (legal_hold_policy_json->'required' IS DISTINCT FROM 'true'::jsonb OR output_legal_hold_id IS NOT NULL)
                ))
            );
            CREATE INDEX doc_render_jobs_status ON files.doc_render_jobs (company_id, status, created_at);
            SQL);

        $rls->forTable('doc_templates')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->companyScoped(
                scopeColumn: 'company_id',
                activeScopeGuc: 'flexcrm.active_company_id',
                visibleScopesGuc: 'flexcrm.visible_company_ids',
                modeGuc: 'flexcrm.company_mode',
                activeScopeFallbackGuc: 'flexcrm.company_id',
            )
            ->applyToTable();
        $db->statement('REVOKE INSERT, UPDATE, DELETE ON TABLE files.doc_templates FROM office_files_runtime, office_files_worker');
        $db->statement('GRANT INSERT, UPDATE (active_version_id, title, is_active, updated_at) ON TABLE files.doc_templates TO office_files_runtime');
        $db->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE files.doc_templates TO office_files_migrator');
        $db->statement('GRANT SELECT ON TABLE files.doc_templates TO flexcrm_archiver, flexcrm_replicator');

        $rls->forTable('doc_template_versions')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->companyScoped(
                scopeColumn: 'company_id',
                activeScopeGuc: 'flexcrm.active_company_id',
                visibleScopesGuc: 'flexcrm.visible_company_ids',
                modeGuc: 'flexcrm.company_mode',
                activeScopeFallbackGuc: 'flexcrm.company_id',
            )
            ->appendOnlyWorm()
            ->applyToTable();
        $db->statement('REVOKE INSERT ON TABLE files.doc_template_versions FROM office_files_worker');
        $db->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE files.doc_template_versions TO office_files_migrator');
        $db->statement('GRANT SELECT ON TABLE files.doc_template_versions TO flexcrm_archiver, flexcrm_replicator');

        $rls->forTable('doc_render_jobs')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->companyScoped(
                scopeColumn: 'company_id',
                activeScopeGuc: 'flexcrm.active_company_id',
                visibleScopesGuc: 'flexcrm.visible_company_ids',
                modeGuc: 'flexcrm.company_mode',
                activeScopeFallbackGuc: 'flexcrm.company_id',
            )
            ->allowDelete(false)
            ->applyToTable();
        $db->statement('REVOKE INSERT, UPDATE ON TABLE files.doc_render_jobs FROM office_files_runtime, office_files_worker');
        $db->statement(
            'GRANT INSERT (id, company_id, template_id, template_version_id, idempotency_key, request_fingerprint, target_drive_id, '
            .'target_folder_node_id, output_format, source_entity_type, source_entity_id, legal_hold_policy_json, data_snapshot_jcs, '
            .'data_snapshot_sha256, requested_by_user_id, requested_active_role, traceparent) ON TABLE files.doc_render_jobs TO office_files_runtime'
        );
        $db->statement(
            'GRANT UPDATE (status, lease_token, lease_until, error_code, started_at, finished_at, output_node_id, output_revision_id, '
            .'output_blob_ref, output_sha256, output_size_bytes, output_legal_hold_id) ON TABLE files.doc_render_jobs TO office_files_worker'
        );
        $db->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE files.doc_render_jobs TO office_files_migrator');
        $db->statement('GRANT SELECT ON TABLE files.doc_render_jobs TO flexcrm_archiver, flexcrm_replicator');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->prepareMigrationTransaction($db);
        $db->unprepared(
            'DROP TABLE files.doc_render_jobs; DROP TABLE files.doc_templates, files.doc_template_versions;'
        );
    }

    private function prepareMigrationTransaction(ConnectionInterface $db): void
    {
        $driver = method_exists($db, 'getDriverName') ? $db->getDriverName() : 'pgsql';
        $txLevel = method_exists($db, 'transactionLevel') ? $db->transactionLevel() : 0;
        if ($driver !== 'pgsql' || $txLevel < 1
            || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Template migrations require a PostgreSQL 19 migration transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO pg_catalog, files, ext, pg_temp');
    }
};
