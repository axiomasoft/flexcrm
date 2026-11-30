<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    protected $connection = 'pgsql';

    private const INDEXES = [
        'idx_v_nodes_tenant_drive_parent_active' => 'ON files.v_nodes (tenant_id, drive_id, parent_id, kind, name, id) WHERE trashed_at IS NULL',
        'idx_v_nodes_tenant_drive_roots' => 'ON files.v_nodes (tenant_id, drive_id, id) INCLUDE (inherit_grants) WHERE parent_id IS NULL AND trashed_at IS NULL',
        'idx_v_nodes_name_trgm_active' => 'ON files.v_nodes USING gin (name ext.gin_trgm_ops) WHERE trashed_at IS NULL',
        'idx_v_node_grants_tenant_subject_node' => 'ON files.v_node_grants (tenant_id, subject_type, subject_id, node_id) INCLUDE (scope, role_key, expires_at)',
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $db->statement("SET lock_timeout = '2s'");
        $db->statement("SET statement_timeout = '60s'");
        foreach (self::INDEXES as $index => $definition) {
            $invalid = $db->scalar(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM pg_catalog.pg_index
                    WHERE indexrelid = pg_catalog.to_regclass(?) AND NOT indisvalid
                )
                SQL, ['files.'.$index], false);
            if ($invalid === true) {
                $db->statement("DROP INDEX CONCURRENTLY files.{$index}");
            }
            $db->statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$index} {$definition}");
        }
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = DB::connection($this->getConnection());
        $db->statement("SET lock_timeout = '2s'");
        $db->statement("SET statement_timeout = '60s'");
        foreach (array_keys(self::INDEXES) as $index) {
            $db->statement("DROP INDEX CONCURRENTLY IF EXISTS files.{$index}");
        }
    }
};
