<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Database\TenantAiSchemaMigration;

return new class extends TenantAiSchemaMigration
{
    public function up(): void
    {
        $path = __DIR__.'/../../../../modules/ai/AgentRuntime/src/Infrastructure/Database/agentools-postgres-0.1.0.sql';
        $ddl = file_get_contents($path);
        if ($ddl === false || $ddl === '') {
            throw new RuntimeException('The host-managed AgenTools schema is unavailable.');
        }
        $db = $this->enter('ai_agt');
        $this->createSchema($db, 'ai_agt');
        // pg_catalog precedes this search path implicitly while CREATE targets ai_agt.
        $db->unprepared('SET LOCAL search_path = ai_agt, pg_temp');
        $db->unprepared($ddl);
        $tables = $db->select(<<<'SQL'
            SELECT c.relname, EXISTS (
                SELECT 1 FROM pg_catalog.pg_attribute a
                WHERE a.attrelid = c.oid AND a.attname = 'tenant_id' AND a.attnotnull AND NOT a.attisdropped
                    AND a.atttypid = 'pg_catalog.text'::regtype
            ) AS is_scoped
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'ai_agt' AND c.relkind IN ('r','p')
            ORDER BY c.relname
            SQL, [], false);
        if (!$db->pretending() && count($tables) < 40) {
            throw new RuntimeException('Incomplete AgenTools table inventory.');
        }
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) IS NOT NULL
            AND tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))
            SQL;
        foreach ($tables as $table) {
            if ($table->is_scoped !== true || preg_match('/\A[a-z][a-z0-9_]+\z/', $table->relname) !== 1) {
                throw new RuntimeException('AgenTools tables require a non-null text tenant_id.');
            }
            $grants = in_array($table->relname, [
                'confirmation_previews', 'confirmation_proofs', 'agentools_events', 'source_invalidation_receipts',
                'payload_access_audit', 'source_tombstones', 'action_origins',
            ], true) ? 'SELECT, INSERT' : 'SELECT, INSERT, UPDATE';
            if (in_array($table->relname, ['action_current', 'model_cache_entry', 'model_cache_warm'], true)) {
                $grants .= ', DELETE';
            }
            $this->protect($db, 'ai_agt.'.$table->relname, $scope, $grants);
        }
        $db->unprepared('RESET ROLE');
    }

    public function down(): void
    {
        $db = $this->enter('ai_agt', rollback: true);
        $db->unprepared('DROP SCHEMA ai_agt CASCADE; RESET ROLE;');
    }
};
