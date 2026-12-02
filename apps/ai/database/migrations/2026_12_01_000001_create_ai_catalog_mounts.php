<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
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
        return 'ai';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->enter('ai');
        $db->unprepared(<<<'SQL'
            CREATE TABLE ai.ai_catalog_mounts (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid NOT NULL,
                catalog_code varchar(64) NOT NULL,
                remote_catalog_tenant_ulid char(26) COLLATE "C" NOT NULL,
                remote_catalog_kb_ulid char(26) COLLATE "C" NOT NULL,
                pinned_snapshot_ulid char(26) COLLATE "C" NOT NULL,
                manifest_digest char(64) NOT NULL CHECK (manifest_digest ~ '^[0-9a-f]{64}$'),
                tariff_feature_key varchar(64) NOT NULL,
                max_disclosure_mode text NOT NULL CHECK (max_disclosure_mode IN ('citation', 'snippet')),
                state text NOT NULL CHECK (state IN ('active', 'revoked')),
                mounted_at timestamptz NOT NULL DEFAULT pg_catalog.now(),
                revoked_at timestamptz,
                UNIQUE (company_id, catalog_code),
                CHECK ((state = 'revoked') = (revoked_at IS NOT NULL))
            );
            SQL);
        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
            SQL;
        $this->protect($db, 'ai.ai_catalog_mounts', $scope, 'SELECT, INSERT, UPDATE');
        $db->unprepared('RESET ROLE');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $this->enter('ai', rollback: true)->unprepared('DROP TABLE ai.ai_catalog_mounts; RESET ROLE');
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
