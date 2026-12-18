<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'tasks'; }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $tasks = TaskTable::Tasks->qualified($db);
        $scope = <<<SQL
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND company_id = (SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)
            AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            AND EXISTS (SELECT FROM $tasks t WHERE t.company_id = task_origins.company_id
                AND t.id = task_origins.task_id AND t.deleted_at IS NULL)
            SQL;

        $db->unprepared(<<<SQL
            CREATE TABLE tasks.task_origins (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                task_id uuid NOT NULL,
                kind text NOT NULL CHECK (kind IN ('message', 'shape')),
                source_space text NOT NULL,
                container_id uuid NOT NULL,
                item_id uuid NOT NULL,
                creator_id uuid NOT NULL,
                operation_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, task_id),
                UNIQUE (company_id, operation_id),
                FOREIGN KEY (company_id, task_id) REFERENCES $tasks(company_id, id),
                CHECK ((kind = 'message' AND source_space IN ('messenger', 'entity_discussions'))
                    OR (kind = 'shape' AND source_space = 'canvas'))
            );
            CREATE INDEX task_origins_source_idx ON tasks.task_origins (company_id, source_space, container_id, item_id);
            ALTER TABLE tasks.task_origins ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.task_origins FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.task_origins FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT ON tasks.task_origins TO crm_core_runtime;
            CREATE POLICY local_select ON tasks.task_origins FOR SELECT TO crm_core_runtime USING ($scope);
            CREATE POLICY local_insert ON tasks.task_origins FOR INSERT TO crm_core_runtime WITH CHECK (
                $scope AND creator_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
            );
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable source creation and retain origins during application rollback.');
    }
};
