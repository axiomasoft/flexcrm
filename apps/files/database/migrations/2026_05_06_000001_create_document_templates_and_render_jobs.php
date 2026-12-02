<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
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

        $this->protect($db, 'doc_templates', [
            'INSERT' => 'office_files_runtime',
            'UPDATE (active_version_id, title, is_active, updated_at)' => 'office_files_runtime',
        ]);
        $this->protect($db, 'doc_template_versions', ['INSERT' => 'office_files_runtime']);
        $this->protect($db, 'doc_render_jobs', [
            'INSERT (id, company_id, template_id, template_version_id, idempotency_key, request_fingerprint, target_drive_id, '
                .'target_folder_node_id, output_format, source_entity_type, source_entity_id, legal_hold_policy_json, data_snapshot_jcs, '
                .'data_snapshot_sha256, requested_by_user_id, requested_active_role, traceparent)' => 'office_files_runtime',
            'UPDATE (status, lease_token, lease_until, error_code, started_at, finished_at, output_node_id, output_revision_id, '
                .'output_blob_ref, output_sha256, output_size_bytes, output_legal_hold_id)' => 'office_files_worker',
        ]);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->connection()->unprepared(
            'DROP TABLE files.doc_render_jobs; DROP TABLE files.doc_templates, files.doc_template_versions;'
        );
    }

    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->getDriverName() !== 'pgsql' || $db->transactionLevel() < 1
            || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Template migrations require a PostgreSQL 19 migration transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO pg_catalog, files, ext, pg_temp');

        return $db;
    }

    /** @param array<string,string> $grants */
    private function protect(Connection $db, string $table, array $grants): void
    {
        $relation = 'files.'.$table;
        $online = 'office_files_runtime, office_files_worker';
        $system = 'office_files_maintenance, office_files_migrator';
        $company = "company_id = (SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)";
        $deny = "false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $systemMode = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->statement("REVOKE ALL ON {$relation} FROM PUBLIC, {$online}, {$system}");
        $db->statement("GRANT SELECT ON {$relation} TO {$online}, flexcrm_archiver, flexcrm_replicator");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$relation} TO office_files_migrator");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE {$relation} TO office_files_maintenance");
        $db->statement("ALTER TABLE {$relation} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$relation} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY p_{$table}_select ON {$relation} AS PERMISSIVE FOR SELECT TO {$online} USING ({$company})");
        $seen = ['SELECT' => true];
        foreach ($grants as $grant => $role) {
            $db->statement("GRANT {$grant} ON {$relation} TO {$role}");
            $command = (string) strtok($grant, ' ');
            $seen[$command] = true;
            $using = $command === 'UPDATE' ? "USING ({$company})" : '';
            $db->statement("CREATE POLICY p_{$table}_{$command} ON {$relation} AS PERMISSIVE FOR {$command} TO {$role} {$using} WITH CHECK ({$company})");
        }
        if (!isset($seen['INSERT'])) {
            $db->statement("CREATE POLICY p_{$table}_insert ON {$relation} AS PERMISSIVE FOR INSERT TO {$online} WITH CHECK ({$deny})");
        }
        if (!isset($seen['UPDATE'])) {
            $db->statement("CREATE POLICY p_{$table}_update ON {$relation} AS PERMISSIVE FOR UPDATE TO {$online} USING ({$deny}) WITH CHECK ({$deny})");
        }
        if (!isset($seen['DELETE'])) {
            $db->statement("CREATE POLICY p_{$table}_delete ON {$relation} AS PERMISSIVE FOR DELETE TO {$online} USING ({$deny})");
        }
        $db->statement("CREATE POLICY p_{$table}_system ON {$relation} AS PERMISSIVE FOR ALL TO office_files_maintenance USING ({$systemMode}) WITH CHECK ({$systemMode})");
    }
};
