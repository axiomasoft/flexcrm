<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Proxyma\Database\ProxymaSchemaSets;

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
        return 'ai_pxm';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai_pxm AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai_pxm FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai_pxm TO ai_gateway_runtime, ai_gateway_worker, flexcrm_archiver, flexcrm_replicator;
            SQL);

        // Run the pinned schema set inside this host migration, without registering vendor migration paths.
        $set = (new ProxymaSchemaSets())->sets()[0];
        $files = glob($set->path.'/*.php');
        if ($files === false || $files === []) {
            throw new RuntimeException('The pinned Proxyma schema set is missing.');
        }
        foreach ($files as $file) {
            $migration = require $file;
            if (!$migration instanceof Migration || DB::connection($migration->getConnection()) !== $db) {
                throw new RuntimeException('Proxyma schema set must use the host migration transaction.');
            }
            $migration->up();
        }

        $tables = $db->select(<<<'SQL'
            SELECT c.relname AS name
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'ai_pxm' AND c.relkind = 'r'
                AND c.relname ~ '^pxm_[a-z_]+$' AND c.relowner = 'ai_gateway_owner'::regrole
            SQL);
        if (count($tables) !== 32) {
            throw new RuntimeException('The pinned Proxyma egress schema must contain 32 owned tables.');
        }
        $tenant = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) IS NOT NULL
            AND tenant_key = ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), ''))
                || ':' || (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')))
            SQL;
        $db->unprepared(<<<'SQL'
            CREATE TABLE ai_pxm.webhook_delivery_receipts (
                tenant_key text NOT NULL,
                idempotency_key varchar(128) NOT NULL,
                delivery_id uuid NOT NULL,
                request_digest varchar(72) NOT NULL,
                delivery_digest char(64) NOT NULL,
                receipt jsonb CHECK (receipt IS NULL OR jsonb_typeof(receipt) = 'object'),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (tenant_key, idempotency_key)
            );
            CREATE INDEX webhook_delivery_attempts ON ai_pxm.webhook_delivery_receipts (tenant_key, delivery_id, created_at DESC);
            SQL);
        $tables[] = (object) ['name' => 'webhook_delivery_receipts'];
        foreach ($tables as $row) {
            $table = 'ai_pxm."'.$row->name.'"';
            $db->unprepared(<<<SQL
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_select ON {$table} FOR SELECT TO ai_gateway_runtime, ai_gateway_worker USING ({$tenant});
                CREATE POLICY tenant_insert ON {$table} FOR INSERT TO ai_gateway_runtime, ai_gateway_worker WITH CHECK ({$tenant});
                CREATE POLICY tenant_update ON {$table} FOR UPDATE TO ai_gateway_runtime, ai_gateway_worker USING ({$tenant}) WITH CHECK ({$tenant});
                CREATE POLICY tenant_delete ON {$table} FOR DELETE TO ai_gateway_runtime, ai_gateway_worker USING ({$tenant});
                SQL);
        }
        $db->unprepared(<<<'SQL'
            REVOKE ALL ON ALL TABLES IN SCHEMA ai_pxm FROM PUBLIC;
            REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA ai_pxm FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA ai_pxm TO ai_gateway_runtime, ai_gateway_worker;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA ai_pxm TO ai_gateway_runtime, ai_gateway_worker;
            GRANT SELECT ON ALL TABLES IN SCHEMA ai_pxm TO flexcrm_archiver, flexcrm_replicator;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $this->enter($db);
        $db->unprepared('DROP TABLE ai_pxm.webhook_delivery_receipts');
        $set = (new ProxymaSchemaSets())->sets()[0];
        $files = glob($set->path.'/*.php');
        if ($files === false || $files === []) {
            throw new RuntimeException('The pinned Proxyma schema set is missing.');
        }
        foreach (array_reverse($files) as $file) {
            $migration = require $file;
            if (!$migration instanceof Migration || DB::connection($migration->getConnection()) !== $db) {
                throw new RuntimeException('Proxyma schema set must use the host migration transaction.');
            }
            $migration->down();
        }
        $db->unprepared('RESET ROLE;');
    }

    private function enter(Connection $db): void
    {
        $pattern = '^(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$';
        if (config('packman.schema.auto_load_migrations') !== false
            || (!$db->pretending() && ($db->transactionLevel() < 1 || $db->scalar(<<<'SQL'
                SELECT current_database() ~ ? AND current_database() = ?
                    AND session_user = 'ai_gateway_migrator' AND current_setting('server_version_num')::int / 10000 = 19
                    AND to_regclass('public.tenant_binding') IS NOT NULL
                SQL, [$pattern, $db->getDatabaseName()], false) !== true))) {
            throw new RuntimeException('Proxyma migrations require PostgreSQL 19 tenant DB, ai_gateway_migrator and host-managed schema.');
        }
        $db->unprepared("SET LOCAL ROLE ai_gateway_owner; SET LOCAL search_path = ai_pxm, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
    }
};
