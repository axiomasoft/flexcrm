<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public $withinTransaction = false;

    public function cell(): string
    {
        return 'ai';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'ai_gateway_owner';
    }

    protected function targetSchema(): string
    {
        return 'ai_knk';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->enter('ai_knk');
        $this->createSchema($db, 'ai_knk');
        $schema = file_get_contents(__DIR__.'/../../../../modules/ai/KnowledgeRag/src/Infrastructure/Database/knowkit-0.1.0.sql');
        if ($schema === false || preg_match_all('/^CREATE TABLE ([a-z_]+) \(/m', $schema, $matches) !== 64) {
            throw new RuntimeException('The host KnowKit schema must define 64 tables.');
        }

        $db->unprepared('SET search_path = ai_knk, pg_temp');
        $db->unprepared($schema);
        foreach ($matches[1] as $table) {
            $column = $table === 'tenants' ? 'id' : 'tenant_id';
            $predicate = "{$column} = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.knowkit_tenant_ulid', true), '')::char(26))";
            $this->protect($db, 'ai_knk.'.$table, $predicate, 'SELECT, INSERT, UPDATE, DELETE');
            $db->unprepared("REVOKE INSERT, UPDATE, DELETE ON ai_knk.{$table} FROM ai_gateway_runtime");
        }
        $db->unprepared('RESET search_path');
    }

    protected function downTenant(ConnectionInterface $db): void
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
        $db->unprepared('DROP SCHEMA ai_knk CASCADE; RESET search_path');
    }

    private function enter(string $schema, bool $rollback = false): \Illuminate\Database\Connection
    {
        $db = \Illuminate\Support\Facades\DB::connection($this->getConnection());
        if ($this->withinTransaction === false) {
            $db->unprepared("SET search_path = pg_catalog, {$schema}, ext, pg_temp; SET lock_timeout = '2s'");
        } else {
            $db->unprepared("SET LOCAL search_path = pg_catalog, {$schema}, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        }

        return $db;
    }

    private function createSchema(\Illuminate\Database\Connection $db, string $schema): void
    {
        $db->unprepared(<<<SQL
            CREATE SCHEMA IF NOT EXISTS {$schema} AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA {$schema} FROM PUBLIC;
            GRANT USAGE ON SCHEMA {$schema} TO ai_gateway_runtime, ai_gateway_worker, flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    private function protect(\Illuminate\Database\Connection $db, string $table, string $predicate, string $grants): void
    {
        $db->unprepared(<<<SQL
            ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenant_select ON {$table} FOR SELECT TO ai_gateway_runtime, ai_gateway_worker USING ({$predicate});
            CREATE POLICY tenant_insert ON {$table} FOR INSERT TO ai_gateway_runtime, ai_gateway_worker WITH CHECK ({$predicate});
            CREATE POLICY tenant_update ON {$table} FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker USING ({$predicate}) WITH CHECK ({$predicate});
            CREATE POLICY tenant_delete ON {$table} FOR DELETE TO ai_gateway_runtime, ai_gateway_worker USING ({$predicate});
            REVOKE ALL ON {$table} FROM PUBLIC, ai_gateway_runtime, ai_gateway_worker;
            GRANT {$grants} ON {$table} TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON {$table} TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }
};
