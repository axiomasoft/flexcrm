<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;
use Vaulter\Collaboration\Schema\CollaborationSchema;
use Vaulter\Collaboration\Schema\StrictRoomSchema;

final class CollaborationTables
{
    public const array TABLES = [
        'v_collaboration_heads',
        'v_collaboration_updates',
        'v_collaboration_receipts',
        'v_collaboration_permission_versions',
        'v_collaboration_client_ids',
        'v_collaboration_commands',
    ];

    private const string COMPANY = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
    private const string TENANT = "(SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)";
    private const string ROLES = 'office_files_runtime, office_files_worker';

    public static function create(Connection $db, CollaborationSchema $schema, StrictRoomSchema $rooms): void
    {
        foreach (self::TABLES as $table) {
            $schema->create(substr($table, 2));
        }
        $schema->boundCompactionLeases();
        $rooms->addOwnership();
        $rooms->indexCommands();
        $schema->indexCompactionScans();
        $db->unprepared(<<<'SQL'
            ALTER TABLE files.v_collaboration_heads
                ADD COLUMN tail_bytes bigint NOT NULL DEFAULT 0 CHECK (tail_bytes >= 0),
                ADD COLUMN tail_wire_bytes bigint NOT NULL DEFAULT 0 CHECK (tail_wire_bytes >= 0),
                ADD COLUMN tail_oldest_at timestamp,
                ADD COLUMN tail_latest_at timestamp,
                ADD CHECK (profile = 'strict');
            ALTER TABLE files.v_collaboration_updates ADD COLUMN payload_raw boolean NOT NULL DEFAULT false;
            ALTER TABLE files.v_collaboration_client_ids ADD CHECK (
                writer_kind = 'historical'
                OR (writer_kind = 'browser' AND client_id BETWEEN 2147483648 AND 4294967295)
                OR (writer_kind = 'server' AND client_id BETWEEN 1 AND 2147483647)
            );
            ALTER TABLE files.v_collaboration_permission_versions
                DROP CONSTRAINT v_collaboration_permission_versions_pkey,
                ADD COLUMN tenant_id uuid NOT NULL,
                ADD COLUMN changed_in xid8,
                ADD COLUMN tariff_account_id uuid CHECK (tariff_account_id IS NULL OR scope_key = 'global'),
                ADD COLUMN tariff_epoch bigint NOT NULL DEFAULT 0,
                ADD COLUMN published_version bigint NOT NULL DEFAULT 0 CHECK (published_version BETWEEN 0 AND version),
                -- Vaulter reads literal scope keys under RLS. Files owns writes so the same key can exist in each company.
                ADD PRIMARY KEY (tenant_id, scope_key),
                ADD CHECK (version BETWEEN 0 AND 9007199254740991);
            CREATE INDEX v_collaboration_pending_control ON files.v_collaboration_permission_versions (updated_at, tenant_id, scope_key)
                WHERE published_version < version;
            CREATE INDEX v_collaboration_changed_in ON files.v_collaboration_permission_versions (tenant_id, changed_in);
            CREATE INDEX v_collaboration_tariff_account ON files.v_collaboration_permission_versions (tariff_account_id, tenant_id)
                WHERE tariff_account_id IS NOT NULL;
            SQL);

        foreach (self::TABLES as $table) {
            self::protect($db, $table);
        }
    }

    private static function protect(Connection $db, string $table): void
    {
        $relation = 'files.'.$table;
        $versionTable = $table === 'v_collaboration_permission_versions';
        $default = "NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid";
        if (in_array($table, ['v_collaboration_heads', 'v_collaboration_updates', 'v_collaboration_receipts'], true)) {
            $db->statement("ALTER TABLE {$relation} ADD COLUMN tenant_id uuid NOT NULL DEFAULT {$default}");
        } elseif (!$versionTable) {
            $db->statement("ALTER TABLE {$relation} ALTER COLUMN tenant_id SET NOT NULL");
        }
        $predicate = 'tenant_id = '.self::COMPANY.' AND tenant_id = '.self::TENANT;
        if (!$versionTable) {
            // Commands can retain a receipt after the document is deleted.
            $predicate .= " AND (document_id IS NULL OR EXISTS (SELECT 1 FROM files.v_documents d
                WHERE d.id = {$table}.document_id AND d.tenant_id = ".self::TENANT.'))';
        }
        $roles = self::ROLES;
        $db->statement("REVOKE ALL ON {$relation} FROM PUBLIC, {$roles}");
        $db->statement("GRANT SELECT ON {$relation} TO {$roles}, flexcrm_archiver, flexcrm_replicator");
        $db->statement("ALTER TABLE {$relation} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$relation} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY p_{$table}_select ON {$relation} FOR SELECT TO {$roles} USING ({$predicate})");
        if ($versionTable) {
            $db->statement("CREATE POLICY p_{$table}_owner ON {$relation} FOR ALL TO office_files_owner USING (true) WITH CHECK (true)");
            return;
        }

        $db->statement("GRANT INSERT, UPDATE, DELETE ON {$relation} TO {$roles}, office_files_maintenance, office_files_migrator");
        $db->statement("GRANT SELECT ON {$relation} TO office_files_maintenance, office_files_migrator");
        $db->statement("CREATE POLICY p_{$table}_insert ON {$relation} FOR INSERT TO {$roles} WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_update ON {$relation} FOR UPDATE TO {$roles} USING ({$predicate}) WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_delete ON {$relation} FOR DELETE TO {$roles} USING ({$predicate})");
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->statement("CREATE POLICY p_{$table}_system ON {$relation} FOR ALL TO office_files_maintenance, office_files_migrator USING ({$system}) WITH CHECK ({$system})");
    }
}
