<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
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
        if (config('packman.schema.auto_load_migrations') !== false) {
            throw new RuntimeException('Proxyma migrations require host-managed schema (packman.schema.auto_load_migrations=false).');
        }

        $db->unprepared("SET LOCAL search_path = ai_pxm, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS ai_pxm AUTHORIZATION ai_gateway_owner;
            REVOKE ALL ON SCHEMA ai_pxm FROM PUBLIC;
            GRANT USAGE ON SCHEMA ai_pxm TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, flexcrm_archiver, flexcrm_replicator;
            SQL);

        // Run the pinned schema set inside this host migration, without registering vendor migration paths.
        $set = (new ProxymaSchemaSets())->sets()[0];
        $files = glob($set->path.'/*.php');
        if ($files === false || $files === []) {
            throw new RuntimeException('The pinned Proxyma schema set is missing.');
        }
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $migration = require $file;
            if (!$migration instanceof Migration || $migration->getConnection() !== null) {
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
        if (!in_array(count($tables), [31, 32], true)) {
            throw new RuntimeException('The pinned Proxyma egress schema must contain 31 or 32 owned tables.');
        }

        $tenant = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid) IS NOT NULL
            AND tenant_key = ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), ''))
                || ':' || (SELECT COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                    NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
                )))
            SQL;

        $db->unprepared(<<<'SQL'
            CREATE TABLE ai_pxm.webhook_delivery_receipts (
                tenant_key text NOT NULL,
                idempotency_key varchar(128) NOT NULL,
                delivery_id uuid NOT NULL,
                request_digest varchar(72) NOT NULL,
                delivery_digest char(64) NOT NULL,
                receipt jsonb CHECK (receipt IS NULL OR jsonb_typeof(receipt) = 'object'),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (tenant_key, idempotency_key)
            );
            CREATE INDEX webhook_delivery_attempts ON ai_pxm.webhook_delivery_receipts (tenant_key, delivery_id, created_at DESC);
            SQL);

        $tables[] = (object) ['name' => 'webhook_delivery_receipts'];
        foreach ($tables as $row) {
            $tableName = (string) $row->name;
            $isReceipt = $tableName === 'webhook_delivery_receipts';
            $rls->forTable($tableName)
                ->forRuntimeRoles(['ai_gateway_runtime', 'ai_gateway_worker'])
                ->withMaintenanceRole('ai_gateway_maintenance')
                ->withDenyGuardGuc('flexcrm.account_id')
                ->allowDelete(!$isReceipt)
                ->withCustomPredicates(
                    select: $tenant,
                    insert: $tenant,
                    updateUsing: $tenant,
                    updateCheck: $tenant,
                    delete: $tenant,
                )
                ->applyToTable();
        }

        $db->unprepared(<<<'SQL'
            REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA ai_pxm FROM PUBLIC;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA ai_pxm TO ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance;
            GRANT SELECT ON ALL TABLES IN SCHEMA ai_pxm TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared("SET LOCAL search_path = ai_pxm, ext, pg_temp; SET LOCAL lock_timeout = '2s'");
        $db->unprepared('DROP TABLE IF EXISTS ai_pxm.webhook_delivery_receipts;');
        $set = (new ProxymaSchemaSets())->sets()[0];
        $files = glob($set->path.'/*.php');
        if ($files === false || $files === []) {
            throw new RuntimeException('The pinned Proxyma schema set is missing.');
        }
        sort($files, SORT_STRING);
        foreach (array_reverse($files) as $file) {
            $migration = require $file;
            if (!$migration instanceof Migration || $migration->getConnection() !== null) {
                throw new RuntimeException('Proxyma schema set must use the host migration transaction.');
            }
            $migration->down();
        }
    }
};
