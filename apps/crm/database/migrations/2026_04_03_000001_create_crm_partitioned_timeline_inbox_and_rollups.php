<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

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
        return 'crm';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    private const array TABLES = [
        'crm_timeline', 'crm_timeline_targets', 'crm_activities', 'crm_activity_targets',
        'crm_conversations', 'crm_routing_cursors', 'crm_activity_rollups', 'crm_deal_metrics_daily',
        'crm_owner_pipeline_daily', 'crm_conversion_funnel_daily', 'crm_rotten_queue',
        'crm_forecast_rollup', 'crm_health_overrides', 'crm_account_health',
    ];


    private function connection(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            "SELECT pg_catalog.current_setting('server_version_num')::int / 10000 = 19", [], false,
        )) {
            throw new RuntimeException('CRM timeline migration requires a PostgreSQL 19 transaction.');
        }

        $db->unprepared("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '60s'; SET LOCAL ROLE crm_core_owner; SET LOCAL search_path = pg_catalog, crm, pg_temp");

        return $db;
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->connection();
        $directory = dirname(__DIR__, 4).'/modules/crm/Sales/src/Infrastructure/Persistence/Sql';
        foreach (['timeline-inbox', 'timeline-rollups', 'timeline-partitions', 'timeline-quota'] as $name) {
            $sql = file_get_contents($directory.'/'.$name.'.sql');
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('Missing CRM migration SQL: '.$name);
            }
            $db->unprepared($sql);
        }

        $wireSql = (string) preg_replace(
            '/\bCREATE\s+POLICY\s+wire_account_isolation\b.*?;/is',
            '',
            (new WireCommandStore('crm', 'crm_inbox_wire_commands', false))->schemaSql('flexcrm.account_id'),
        );
        $db->unprepared($wireSql);
        $wireScope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)";
        $rls->forTable('crm_inbox_wire_commands', 'crm_inbox_wire')
            ->forRuntimeRoles(['crm_core_runtime'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->allowDelete(false)
            ->withCustomPredicates(
                select: $wireScope,
                insert: $wireScope,
                updateUsing: $wireScope,
                updateCheck: $wireScope,
                delete: $wireScope,
            )
            ->applyToTable();
        $db->unprepared('REVOKE ALL ON crm.crm_inbox_wire_commands FROM crm_core_worker; GRANT SELECT ON crm.crm_inbox_wire_commands TO flexcrm_archiver, flexcrm_replicator;');
        foreach (self::TABLES as $table) {
            $db->statement('SELECT crm.apply_timeline_table_policies(CAST(? AS name))', [$table]);
        }
        $db->unprepared(<<<'SQL'
            ALTER TABLE crm.crm_requests ADD CONSTRAINT crm_requests_conversation_fk
                FOREIGN KEY (company_id, conversation_id) REFERENCES crm.crm_conversations (company_id, id) NOT VALID;
            CREATE INDEX crm_relations_sweep_idx ON crm.crm_relations (company_id, id) WHERE archived_at IS NULL;
            SELECT crm.ensure_timeline_horizon();
            GRANT MAINTAIN ON ALL TABLES IN SCHEMA crm TO crm_core_maintenance;
            RESET ROLE;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->connection();
        $tables = implode(', ', array_map(static fn (string $table): string => 'crm.'.$table, self::TABLES));
        $db->unprepared(<<<SQL
            DROP INDEX crm.crm_relations_sweep_idx;
            ALTER TABLE crm.crm_requests DROP CONSTRAINT crm_requests_conversation_fk;
            DROP FUNCTION crm.ensure_timeline_horizon(), crm.ensure_timeline_partition(date), crm.apply_timeline_table_policies(name);
            DROP FUNCTION crm.reconcile_entity_quotas(uuid);
            DROP POLICY p_crm_deals_quota_reconcile ON crm.crm_deals;
            DROP POLICY p_crm_contacts_quota_reconcile ON crm.crm_contacts;
            DROP POLICY p_crm_pipelines_quota_reconcile ON crm.crm_pipelines;
            DROP TABLE $tables, crm.crm_inbox_wire_commands;
            RESET ROLE;
            SQL);
    }
};
