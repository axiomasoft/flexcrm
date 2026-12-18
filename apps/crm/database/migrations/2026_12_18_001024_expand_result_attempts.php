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
            AND EXISTS (SELECT FROM $tasks t WHERE t.company_id = result_attempts.company_id
                AND t.id = result_attempts.task_id AND t.deleted_at IS NULL)
            SQL;

        $db->unprepared(<<<SQL
            CREATE TABLE tasks.result_attempts (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                task_id uuid NOT NULL,
                attempt_no integer NOT NULL CHECK (attempt_no > 0),
                submitted_by uuid NOT NULL,
                submitted_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                result_text text,
                result_url text,
                decision text NOT NULL DEFAULT 'pending' CHECK (decision IN ('pending', 'returned', 'accepted', 'cancelled')),
                reviewer_id uuid,
                decided_at timestamptz,
                reason text,
                operation_id uuid NOT NULL,
                decision_operation_id uuid,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, task_id, attempt_no),
                UNIQUE (company_id, operation_id),
                UNIQUE (company_id, decision_operation_id),
                FOREIGN KEY (company_id, task_id) REFERENCES $tasks(company_id, id),
                CHECK ((decision = 'pending') = (reviewer_id IS NULL AND decided_at IS NULL AND decision_operation_id IS NULL)),
                CHECK (decision = 'pending' OR (reviewer_id IS NOT NULL AND decided_at IS NOT NULL AND decided_at >= submitted_at AND decision_operation_id IS NOT NULL)),
                CHECK (decision <> 'returned' OR (reason IS NOT NULL AND length(btrim(reason)) > 0)),
                CHECK (reason IS NULL OR octet_length(reason) <= 4096),
                CHECK (result_text IS NULL OR (octet_length(result_text) <= 16384 AND result_text ~ '[^[:space:]]')),
                CHECK (result_url IS NULL OR (octet_length(result_url) <= 2048 AND position(chr(92) IN result_url) = 0
                    AND result_url ~ '^https://([A-Za-z0-9][A-Za-z0-9.-]*|\[[0-9A-Fa-f:.]+\])(:[0-9]{1,5})?([/?#][^[:space:][:cntrl:]]*)?$')),
                -- F2.4: локальный CHECK до разрешения ссылок F3.4.
                CONSTRAINT result_attempts_inline_xor CHECK (num_nonnulls(result_text, result_url) = 1)
            );
            CREATE UNIQUE INDEX result_attempts_one_pending ON tasks.result_attempts (company_id, task_id) WHERE decision = 'pending';
            CREATE INDEX result_attempts_history_idx ON tasks.result_attempts (company_id, task_id, attempt_no DESC, id DESC);
            ALTER TABLE tasks.result_attempts ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tasks.result_attempts FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON tasks.result_attempts FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT, INSERT ON tasks.result_attempts TO crm_core_runtime;
            GRANT UPDATE (decision, reviewer_id, decided_at, reason, decision_operation_id, version, updated_at)
                ON tasks.result_attempts TO crm_core_runtime;
            CREATE POLICY local_select ON tasks.result_attempts FOR SELECT TO crm_core_runtime USING ($scope);
            CREATE POLICY local_insert ON tasks.result_attempts FOR INSERT TO crm_core_runtime WITH CHECK (
                $scope AND submitted_by = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)
                AND decision = 'pending' AND version = 1 AND reason IS NULL
            );
            CREATE POLICY local_update ON tasks.result_attempts FOR UPDATE TO crm_core_runtime
                USING ($scope AND decision = 'pending')
                WITH CHECK ($scope AND decision <> 'pending' AND version = 2
                    AND reviewer_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid));
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        throw new LogicException('Disable extended submission and retain task result history during application rollback.');
    }
};
