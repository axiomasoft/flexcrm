<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema;

use Illuminate\Database\Connection;
use Vaulter\Schema\HostKeyColumns;
use Vaulter\Sheets\Schema\SheetsSchema;

final class SheetTables
{
    public const array TABLES = [
        'v_sheets_commands',
        'v_sheets_exchange_jobs',
        'v_sheets_exchange_admissions',
        'v_sheets_realtime_links',
        'v_sheets_projection_builds',
        'v_sheets_projection_heads',
        'v_sheets_projection_sheets',
        'v_sheets_projection_tables',
        'v_sheets_projection_columns',
        'v_sheets_projection_rows',
        'v_sheets_projection_cells',
    ];

    private const array OWNERS = [
        'v_sheets_commands' => ['v_documents', 'document_id'],
        'v_sheets_exchange_jobs' => ['v_documents', 'document_id'],
        'v_sheets_exchange_admissions' => ['v_sheets_exchange_jobs', 'job_id'],
        'v_sheets_realtime_links' => ['v_documents', 'document_id'],
        'v_sheets_projection_builds' => ['v_documents', 'document_id'],
        'v_sheets_projection_heads' => ['v_documents', 'document_id'],
        'v_sheets_projection_sheets' => ['v_sheets_projection_builds', 'build_id'],
        'v_sheets_projection_tables' => ['v_sheets_projection_builds', 'build_id'],
        'v_sheets_projection_columns' => ['v_sheets_projection_builds', 'build_id'],
        'v_sheets_projection_rows' => ['v_sheets_projection_builds', 'build_id'],
        'v_sheets_projection_cells' => ['v_sheets_projection_builds', 'build_id'],
    ];

    private const string TENANT = "NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid";
    private const string COMPANY = "NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid";
    private const string ROLES = 'office_files_runtime, office_files_worker';
    private const string MAINTENANCE = 'office_files_migrator, office_files_maintenance';

    public static function create(Connection $db, SheetsSchema $schema): void
    {
        if (HostKeyColumns::sqlType('pgsql') !== 'uuid') {
            throw new \LogicException('Sheets requires UUID Vaulter host keys.');
        }

        foreach (self::TABLES as $table) {
            $schema->create(substr($table, 2));
            if (!in_array($table, array_slice(self::TABLES, 0, 3), true)) {
                $db->statement("ALTER TABLE files.{$table} ADD COLUMN tenant_id uuid NOT NULL DEFAULT ".self::TENANT);
            }
            self::protect($db, $table);
        }

        // Host equivalents of upstream projection metadata migrations.
        $db->unprepared(<<<'SQL'
            ALTER TABLE files.v_sheets_projection_builds ADD COLUMN snapshot text;
            ALTER TABLE files.v_sheets_projection_sheets
                ADD COLUMN row_count integer CHECK (row_count > 0),
                ADD COLUMN column_count integer CHECK (column_count > 0),
                ADD COLUMN empty_formats text;
            ALTER TABLE files.v_sheets_projection_tables ADD COLUMN header_row integer CHECK (header_row > 0);
            ALTER TABLE files.v_sheets_projection_columns ADD COLUMN ordinal integer CHECK (ordinal > 0);
            ALTER TABLE files.v_sheets_projection_rows ADD COLUMN ordinal integer CHECK (ordinal > 0);
            ALTER TABLE files.v_sheets_projection_cells
                ADD COLUMN spill_value jsonb,
                ADD CHECK (row_no <= 1000000 AND column_no <= 16384),
                ADD CHECK (char_length(formula) <= 32768 AND char_length(display_text) <= 32768),
                ADD CHECK (jsonb_typeof(literal) <> 'string' OR char_length(literal #>> '{}') <= 32768),
                ADD CHECK (jsonb_typeof(calculated) <> 'string' OR char_length(calculated #>> '{}') <= 32768),
                ADD CHECK (jsonb_typeof(spill_value) <> 'string' OR char_length(spill_value #>> '{}') <= 32768);
            SQL);
    }

    private static function protect(Connection $db, string $table): void
    {
        [$owner, $foreignKey] = self::OWNERS[$table];
        $relation = 'files.'.$table;
        $tenant = self::TENANT;
        $company = self::COMPANY;
        $roles = self::ROLES;
        $maintenance = self::MAINTENANCE;
        $predicate = "tenant_id = (SELECT {$tenant}) AND tenant_id = (SELECT {$company})";
        $parent = "EXISTS (SELECT 1 FROM files.{$owner} owner_row
            WHERE owner_row.id = {$table}.{$foreignKey} AND owner_row.tenant_id = (SELECT {$tenant}))";
        $predicate .= $table === 'v_sheets_exchange_admissions'
            ? " AND ({$foreignKey} IS NULL OR {$parent})"
            : " AND {$parent}";
        $db->statement("REVOKE ALL ON {$relation} FROM PUBLIC");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$relation} TO {$roles}, {$maintenance}");
        $db->statement("GRANT SELECT ON {$relation} TO flexcrm_archiver, flexcrm_replicator");
        $db->statement("ALTER TABLE {$relation} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$relation} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY p_{$table}_select ON {$relation} FOR SELECT TO {$roles} USING ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_insert ON {$relation} FOR INSERT TO {$roles} WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_update ON {$relation} FOR UPDATE TO {$roles} USING ({$predicate}) WITH CHECK ({$predicate})");
        $db->statement("CREATE POLICY p_{$table}_delete ON {$relation} FOR DELETE TO {$roles} USING ({$predicate})");
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->statement("CREATE POLICY p_{$table}_system ON {$relation} FOR ALL TO {$maintenance} USING ({$system}) WITH CHECK ({$system})");
    }
}
