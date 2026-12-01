<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use Illuminate\Database\Connection;
use LogicException;
use Vaulter\EditorPro\Exchange\Schema\ExchangeSchema;
use Vaulter\EditorPro\Review\Schema\ReviewSchema;
use Vaulter\Schema\HostKeyColumns;

final class EditorProTables
{
    public const array PARENTS = [
        'v_document_revision_pins' => ['document_id' => 'v_documents', 'revision_id' => 'v_document_revisions'],
        'v_document_comment_anchors' => ['document_id' => 'v_documents', 'comment_id' => 'v_node_comments'],
        'v_document_suggestions' => ['document_id' => 'v_documents'],
        'v_document_comment_states' => ['comment_id' => 'v_node_comments'],
        'v_document_exchange_jobs' => [
            'document_id' => 'v_documents',
            'source_blob_id' => 'v_blobs',
            'source_revision_id' => 'v_document_revisions',
            'output_blob_id' => 'v_blobs',
        ],
        'v_document_sections' => ['document_id' => 'v_documents'],
    ];

    public static function create(Connection $db): void
    {
        if (HostKeyColumns::sqlType('pgsql') !== 'uuid') {
            throw new LogicException('Editor Pro requires UUID Vaulter host keys.');
        }

        foreach (array_keys(self::PARENTS) as $table) {
            $exchange = in_array($table, ['v_document_exchange_jobs', 'v_document_sections'], true);
            $schema = $exchange ? app(ExchangeSchema::class) : app(ReviewSchema::class);
            $schema->create(substr($table, 2));
            self::protect($db, $table);
        }

        $db->statement('ALTER TABLE files.v_document_comment_anchors ADD COLUMN bridge_published boolean NOT NULL DEFAULT false');
        $db->statement('ALTER TABLE files.v_document_suggestions ADD COLUMN bridge_context jsonb, ADD COLUMN bridge_published boolean NOT NULL DEFAULT false');
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION files.release_docx_artifact_pins() RETURNS trigger
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp
            AS $body$
            BEGIN
                DELETE FROM files.v_blob_references
                WHERE tenant_id = OLD.tenant_id AND reference_key = OLD.id::text
                    AND ((owner_type = 'editor_pro.docx_source' AND blob_id = OLD.source_blob_id)
                        OR (owner_type = 'editor_pro.docx_output' AND blob_id = OLD.output_blob_id));
                RETURN OLD;
            END;
            $body$;
            REVOKE ALL ON FUNCTION files.release_docx_artifact_pins() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.release_docx_artifact_pins()
                TO office_files_runtime, office_files_worker, office_files_migrator, office_files_maintenance;
            CREATE TRIGGER release_docx_artifact_pins AFTER DELETE ON files.v_document_exchange_jobs
                FOR EACH ROW EXECUTE FUNCTION files.release_docx_artifact_pins();
            SQL);
        $db->statement('CREATE SEQUENCE files.editor_pro_bridge_seq AS bigint');
        $db->statement('GRANT USAGE ON SEQUENCE files.editor_pro_bridge_seq TO office_files_runtime, office_files_worker');
    }

    public static function drop(Connection $db): void
    {
        foreach (array_reverse(array_keys(self::PARENTS)) as $table) {
            $db->statement("DROP TABLE files.{$table}");
        }
        $db->statement('DROP FUNCTION files.release_docx_artifact_pins()');
        $db->statement('DROP SEQUENCE files.editor_pro_bridge_seq');
    }

    private static function protect(Connection $db, string $table): void
    {
        $relation = 'files.'.$table;
        $roles = 'office_files_runtime, office_files_worker';
        $maintenance = 'office_files_migrator, office_files_maintenance';
        $tenant = "(SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)";
        $company = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $predicate = "tenant_id = {$tenant} AND tenant_id = {$company}";
        $db->statement("REVOKE ALL ON {$relation} FROM PUBLIC");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$relation} TO {$roles}, {$maintenance}");
        $db->statement("GRANT SELECT ON {$relation} TO flexcrm_archiver, flexcrm_replicator");
        $db->statement("ALTER TABLE {$relation} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$relation} FORCE ROW LEVEL SECURITY");

        $write = $predicate;
        foreach (self::PARENTS[$table] as $foreignKey => $parent) {
            $optional = $table === 'v_document_exchange_jobs' && $foreignKey !== 'document_id';
            $sameDocument = $parent === 'v_document_revisions' ? " AND parent.document_id = {$table}.document_id" : '';
            $check = "EXISTS (SELECT 1 FROM files.{$parent} parent
                WHERE parent.id = {$table}.{$foreignKey} AND parent.tenant_id = {$tenant}{$sameDocument})";
            $write .= $optional ? " AND ({$foreignKey} IS NULL OR {$check})" : " AND {$check}";
        }

        $db->statement("CREATE POLICY p_editor_select ON {$relation} FOR SELECT TO {$roles} USING ({$predicate})");
        $db->statement("CREATE POLICY p_editor_insert ON {$relation} FOR INSERT TO {$roles} WITH CHECK ({$write})");
        $db->statement("CREATE POLICY p_editor_update ON {$relation} FOR UPDATE TO {$roles} USING ({$predicate}) WITH CHECK ({$write})");
        $db->statement("CREATE POLICY p_editor_delete ON {$relation} FOR DELETE TO {$roles} USING ({$predicate})");
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->statement("CREATE POLICY p_editor_system ON {$relation} FOR ALL TO {$maintenance} USING ({$system}) WITH CHECK ({$system})");
    }
}
