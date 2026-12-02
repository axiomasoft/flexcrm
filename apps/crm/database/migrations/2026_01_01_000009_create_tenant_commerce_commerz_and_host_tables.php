<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Commerz\Schema\CommerzSchemaSets;
use Commerz\Schema\TableNames;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Packman\Schema\Data\Compiler\ConstraintNames;
use Packman\Schema\Data\Compiler\TableNames as PackmanTables;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;
use Packman\Schema\Laravel\SchemaExtensions;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'crm';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function targetSchema(): string
    {
        return 'commerce';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    private const array HOST_TABLES = ['tcom_company_stores', 'tcom_deal_quote_links', 'tcom_order_fx_snapshots'];

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = DB::connection($this->getConnection());
        $previousRole = $this->enter($db);
        if ($db->scalar("SELECT pg_catalog.to_regnamespace('commerce') IS NULL", [], false) === true) {
            $db->unprepared('CREATE SCHEMA commerce AUTHORIZATION crm_core_owner');
        }
        $this->runCommerzMigrations($db, 'up');
        $this->installPlacementKey($db);
        $this->createHostTables($db);
        $this->installPolicies($db);
        $this->installOrderEventProjection($db);
        $this->assertCatalog($db);
        $db->scalar("SELECT pg_catalog.set_config('role', ?, true)", [$previousRole], false);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = DB::connection($this->getConnection());
        $previousRole = $this->enter($db);
        $db->unprepared(<<<'SQL'
            DROP TRIGGER tcom_order_event_outbox ON commerce.cmz_order_events;
            DROP FUNCTION commerce.publish_scoped_order_event();
            DROP TABLE commerce.tcom_order_fx_snapshots, commerce.tcom_deal_quote_links, commerce.tcom_company_stores;
            DROP FUNCTION commerce.reject_fx_snapshot_mutation();
            SQL);
        $this->runCommerzMigrations($db, 'down');
        $db->scalar("SELECT pg_catalog.set_config('role', ?, true)", [$previousRole], false);
    }

    private function enter(Connection $db): string
    {
        if ($db->transactionLevel() === 0 || $db->getDriverName() !== 'pgsql'
            || $db->scalar("SELECT current_setting('server_version_num')::int / 10000", [], false) !== 19
            || $db->scalar("SELECT to_regclass('public.tenant_binding') IS NOT NULL", [], false) !== true) {
            throw new RuntimeException('Tenant commerce migrations require a PostgreSQL 19 tenant transaction.');
        }
        $binding = $db->getConfig('tenant_binding');
        if ($binding !== null && $db->scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM public.tenant_binding b WHERE b.singleton
                    AND b.owner_id = 'tenant-postgres' AND b.protocol IN ('tenant.binding/1', 'tenant-postgres/v1')
                    AND pg_catalog.to_jsonb(b) @> CAST(? AS jsonb)
            )
            SQL, [json_encode($binding, JSON_THROW_ON_ERROR)], false) !== true) {
            throw new RuntimeException('The tenant commerce migration binding does not match.');
        }
        $role = $db->scalar("SELECT current_setting('role')", [], false);
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            SET LOCAL search_path = commerce, ext, pg_temp;
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SQL);

        return $role;
    }

    private function runCommerzMigrations(Connection $db, string $direction): void
    {
        $app = app();
        $paths = CommerzSchemaSets::migrationPaths($app);
        if (count($paths) !== 10 || config('commerz.schema_scope') !== 'tenant'
            || config('packman.schema.auto_load_migrations') !== false) {
            throw new RuntimeException('The ten tenant Commerz schema sets must be available with migration discovery disabled.');
        }
        $migrations = $app->make('migrator')->getMigrationFiles($paths);
        $original = $app->make(TableNames::class);
        $app->instance(TableNames::class, new TableNames(static fn (): PackmanTables => new PackmanTables(
            prefix: 'cmz_',
            ownership: SchemaExtensions::ownershipFor($app->make(SchemaOwnership::class), 'cmz_'),
            connections: $app->make('db'),
            connection: $db->getName(),
            owner: TableNames::OWNER,
        )));
        try {
            foreach ($direction === 'up' ? $migrations : array_reverse($migrations) as $path) {
                $migration = require $path;
                $migration->{$direction}();
            }
        } finally {
            $app->instance(TableNames::class, $original);
        }
    }

    private function installPlacementKey(Connection $db): void
    {
        $legacy = ConstraintNames::unique('cmz_orders', 'cart_id');
        $db->unprepared(<<<SQL
            ALTER TABLE commerce.cmz_orders
                DROP CONSTRAINT "{$legacy}",
                ADD COLUMN placement_id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                ADD COLUMN is_split_placement boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT cmz_orders_cart_placement_uq UNIQUE (cart_id, placement_id);
            CREATE UNIQUE INDEX cmz_orders_single_placement_uq ON commerce.cmz_orders (cart_id)
                WHERE NOT is_split_placement;
            SQL);
    }

    private function createHostTables(Connection $db): void
    {
        $schema = $db->getSchemaBuilder();
        $schema->create('commerce.tcom_company_stores', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('store_id')->unique();
            $table->uuid('channel_id')->unique();
            $table->uuid('company_id')->index();
            $table->char('default_currency', 3)->default('RUB');
            $table->boolean('is_active')->default(true);
        });
        $schema->create('commerce.tcom_deal_quote_links', static function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('pg_catalog.uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('deal_id');
            $table->string('quote_kind', 24);
            $table->uuid('commerz_quote_id');
            $table->boolean('is_primary')->default(false);
            $table->unique(['company_id', 'deal_id', 'quote_kind', 'commerz_quote_id'], 'tcom_deal_quote_links_uq');
            $table->unique(['company_id', 'quote_kind', 'commerz_quote_id'], 'tcom_deal_quote_owner_uq');
        });
        $schema->create('commerce.tcom_order_fx_snapshots', static function (Blueprint $table): void {
            $table->uuid('order_id')->primary();
            $table->uuid('quote_id');
            $table->uuid('company_id')->index();
            $table->char('base_currency', 3)->default('RUB');
            $table->char('quote_currency', 3);
            $table->decimal('fx_rate', 30, 8);
            $table->string('fx_source', 20);
            $table->date('fx_rate_date');
            $table->bigInteger('base_total_minor');
            $table->bigInteger('quote_total_minor');
            $table->char('snapshot_sha256', 64);
            $table->timestampTz('finalized_at', 6);
        });
        $db->unprepared(<<<'SQL'
            ALTER TABLE commerce.tcom_company_stores ADD COLUMN org_path ext.ltree NOT NULL,
                ADD CHECK (default_currency ~ '^[A-Z]{3}$');
            CREATE INDEX tcom_company_stores_org_path_gix ON commerce.tcom_company_stores USING gist (org_path);
            ALTER TABLE commerce.tcom_deal_quote_links ADD CHECK
                (quote_kind IN ('quote_request', 'staged_quote', 'negotiated_quote'));
            CREATE UNIQUE INDEX tcom_deal_primary_quote_uq
                ON commerce.tcom_deal_quote_links (company_id, deal_id) WHERE is_primary;
            ALTER TABLE commerce.tcom_order_fx_snapshots ADD COLUMN org_path ext.ltree NOT NULL,
                ADD CHECK (fx_rate > 0 AND fx_rate NOT IN ('NaN'::numeric, 'Infinity'::numeric)),
                ADD CHECK (base_currency ~ '^[A-Z]{3}$' AND quote_currency ~ '^[A-Z]{3}$'),
                ADD CHECK (fx_source IN ('cbr_rf', 'contract_fixed', 'identity')),
                ADD CHECK (base_total_minor >= 0 AND quote_total_minor >= 0),
                ADD CHECK (snapshot_sha256 ~ '^[a-f0-9]{64}$');
            CREATE FUNCTION commerce.reject_fx_snapshot_mutation() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
                BEGIN
                    RAISE EXCEPTION 'A finalized order FX snapshot is immutable' USING ERRCODE = '55000';
                END;
                $$;
            CREATE TRIGGER tcom_order_fx_snapshot_immutable BEFORE UPDATE OR DELETE
                ON commerce.tcom_order_fx_snapshots FOR EACH ROW EXECUTE FUNCTION commerce.reject_fx_snapshot_mutation();
            SQL);
    }

    private function installPolicies(Connection $db): void
    {
        $roles = 'crm_core_runtime, crm_core_worker';
        $systemRoles = 'crm_core_maintenance, crm_core_migrator';
        $account = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $visible = "company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])";
        $read = "{$account} AND {$visible}";
        $write = "{$read} AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $system = "(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->unprepared(<<<SQL
            GRANT USAGE ON SCHEMA commerce TO {$roles}, {$systemRoles}, flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA commerce TO {$roles}, {$systemRoles};
            GRANT MAINTAIN ON ALL TABLES IN SCHEMA commerce TO crm_core_maintenance;
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA commerce TO {$roles}, {$systemRoles};
            REVOKE INSERT, UPDATE, DELETE ON commerce.tcom_company_stores FROM {$roles};
            SQL);
        foreach (self::HOST_TABLES as $table) {
            $db->unprepared(<<<SQL
                ALTER TABLE commerce.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE commerce.{$table} FORCE ROW LEVEL SECURITY;
                CREATE POLICY p_{$table}_select ON commerce.{$table} FOR SELECT TO {$roles} USING ({$read});
                CREATE POLICY p_{$table}_insert ON commerce.{$table} FOR INSERT TO {$roles} WITH CHECK ({$write});
                CREATE POLICY p_{$table}_update ON commerce.{$table} FOR UPDATE TO {$roles} USING ({$write}) WITH CHECK ({$write});
                CREATE POLICY p_{$table}_delete ON commerce.{$table} FOR DELETE TO {$roles} USING ({$write});
                CREATE POLICY p_{$table}_system ON commerce.{$table} AS PERMISSIVE FOR ALL TO crm_core_maintenance USING ({$system}) WITH CHECK ({$system});
                SQL);
        }
    }

    private function installOrderEventProjection(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION commerce.publish_scoped_order_event() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
                company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
                actor uuid := NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid;
                role_id uuid := NULLIF(current_setting('flexcrm.active_role_id', true), '')::uuid;
                event_type text;
                payload text;
            BEGIN
                event_type := CASE
                    WHEN NEW.type = 'payment_state_changed' AND NEW.data ->> 'to' = 'paid' THEN 'commerce.order.paid'
                    WHEN NEW.type = 'fulfillment_state_changed' AND NEW.data ->> 'to' = 'fulfilled' THEN 'commerce.order.fulfilled'
                END;
                IF event_type IS NULL THEN
                    RETURN NEW;
                END IF;
                IF NOT EXISTS (
                    SELECT FROM commerce.cmz_orders o
                    JOIN commerce.tcom_company_stores s ON s.store_id = o.store_id AND s.channel_id = o.channel_id
                    WHERE o.id = NEW.order_id AND s.company_id = company AND s.is_active
                ) OR account IS NULL THEN
                    RAISE EXCEPTION 'Missing commerce order event scope' USING ERRCODE = '42501';
                END IF;
                payload := format('{"company_id":"%s","entity_id":"%s","entity_type":"order"}', company, NEW.order_id);
                PERFORM integration.publish_event_v1(
                    uuidv7(), 'crm', 'intra_account', event_type,
                    event_type || ':' || NEW.order_id, NEW.id, account, company, 'company', company::text,
                    CASE WHEN actor IS NULL THEN 'system' ELSE 'human' END, actor, role_id, NEW.id,
                    payload::jsonb, ('jcs-sha256-v1:' || encode(sha256(convert_to(payload, 'UTF8')), 'hex'))::varchar,
                    p_occurred_at => NEW.created_at
                );
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION commerce.publish_scoped_order_event() FROM PUBLIC;
            CREATE TRIGGER tcom_order_event_outbox AFTER INSERT ON commerce.cmz_order_events
                FOR EACH ROW EXECUTE FUNCTION commerce.publish_scoped_order_event();
            SQL);
    }

    private function assertCatalog(Connection $db): void
    {
        $inventory = $db->selectOne(<<<'SQL'
            SELECT count(DISTINCT c.oid)::int AS tables, count(a.attname)::int AS tenant_columns
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            LEFT JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
            WHERE n.nspname = 'commerce' AND c.relkind IN ('r', 'p') AND left(c.relname, 4) = 'cmz_'
            SQL, [], false);
        if ($inventory->tables !== 113 || $inventory->tenant_columns !== 0) {
            throw new RuntimeException('The installed Commerz catalog must contain exactly 113 tenant-scoped tables.');
        }
    }
};
