<?php

declare(strict_types=1);

use FlexCrm\Modules\AgentRuntime\Infrastructure\Database\TenantAiSchemaMigration;

return new class extends TenantAiSchemaMigration
{
    public function up(): void
    {
        $db = $this->enter('ai_knk');
        $this->createSchema($db, 'ai_knk');
        $schema = file_get_contents(__DIR__.'/../../../../modules/ai/KnowledgeRag/src/Infrastructure/Database/knowkit-0.1.0.sql');
        if ($schema === false || preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m', $schema, $matches) !== 64) {
            throw new RuntimeException('The host KnowKit schema must define 64 tables.');
        }

        $db->unprepared('SET LOCAL search_path = ai_knk, pg_temp');
        $db->unprepared($schema);
        foreach ($matches[1] as $table) {
            $column = $table === 'tenants' ? 'id' : 'tenant_id';
            $predicate = "{$column} = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.knowkit_tenant_ulid', true), '')::char(26))";
            $this->protect($db, 'ai_knk.'.$table, $predicate, 'SELECT, INSERT, UPDATE, DELETE');
            $db->unprepared("REVOKE INSERT, UPDATE, DELETE ON ai_knk.{$table} FROM ai_gateway_runtime");
        }
        $db->unprepared('RESET ROLE');
    }

    public function down(): void
    {
        $db = $this->enter('ai_knk', rollback: true);
        $foreign = $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_constraint AS c
                JOIN pg_class AS t ON t.oid = c.confrelid
                JOIN pg_class AS r ON r.oid = c.conrelid
                WHERE t.relnamespace = 'ai_knk'::regnamespace AND r.relnamespace <> t.relnamespace
            )
            SQL, [], false);
        if ($foreign === true) {
            throw new RuntimeException('Another schema still references ai_knk.');
        }
        $db->unprepared('DROP SCHEMA ai_knk CASCADE; RESET ROLE');
    }
};
