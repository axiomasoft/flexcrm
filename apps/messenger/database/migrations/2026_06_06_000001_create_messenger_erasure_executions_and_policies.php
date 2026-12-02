<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'messenger';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'messenger_owner';
    }

    protected function targetSchema(): string
    {
        return 'messenger';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    private const array ERASURE_TABLES = [
        'messenger.msg_entity_channels' => ['SELECT'],
        'messenger.msg_entity_subscriptions' => ['SELECT', 'DELETE'],
        'messenger.msg_realtime_publish_intents' => ['SELECT', 'DELETE'],
        'notifications.ntf_notifications' => ['SELECT', 'DELETE'],
        'notifications.ntf_preferences' => ['SELECT', 'DELETE'],
        'notifications.ntf_realtime_delivery_intents' => ['SELECT', 'DELETE'],
    ];

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE messenger.msg_erasure_executions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                erasure_job_id uuid NOT NULL,
                erasure_mode text NOT NULL CHECK (erasure_mode IN ('anonymize_business_context', 'full_purge')),
                status text NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'completed', 'failed')),
                spaces_checked text[] NOT NULL DEFAULT '{}',
                checkpoint jsonb NOT NULL DEFAULT '{}',
                lease_token uuid,
                lease_until timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (company_id, erasure_job_id),
                CHECK ((lease_token IS NULL) = (lease_until IS NULL))
            );
            SQL);

        $scope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
            AND company_id = (SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)
            AND (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                OR ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system' AND current_user = 'messenger_worker'))";
        $deny = "false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $roles = 'messenger_runtime, messenger_worker';

        $db->unprepared(<<<SQL
            ALTER TABLE messenger.msg_erasure_executions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE messenger.msg_erasure_executions FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON messenger.msg_erasure_executions FROM PUBLIC, {$roles};
            GRANT SELECT, INSERT ON messenger.msg_erasure_executions TO {$roles};
            GRANT UPDATE (status, spaces_checked, checkpoint, lease_token, lease_until, updated_at) ON messenger.msg_erasure_executions TO {$roles};
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE messenger.msg_erasure_executions TO messenger_maintenance;
            GRANT SELECT ON TABLE messenger.msg_erasure_executions TO flexcrm_archiver, flexcrm_replicator;
            CREATE POLICY msg_erasure_exec_select ON messenger.msg_erasure_executions AS PERMISSIVE FOR SELECT TO {$roles} USING ({$scope});
            CREATE POLICY msg_erasure_exec_insert ON messenger.msg_erasure_executions AS PERMISSIVE FOR INSERT TO {$roles} WITH CHECK ({$scope});
            CREATE POLICY msg_erasure_exec_update ON messenger.msg_erasure_executions AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY msg_erasure_exec_delete ON messenger.msg_erasure_executions AS PERMISSIVE FOR DELETE TO {$roles} USING ({$deny});
            CREATE POLICY msg_erasure_exec_maintenance ON messenger.msg_erasure_executions AS PERMISSIVE FOR ALL TO messenger_maintenance USING (true) WITH CHECK (true);
            SQL);

        $this->erasurePolicies($db);
    }

    private function erasurePolicies(ConnectionInterface $db): void
    {
        $binding = <<<'SQL'
            (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
            AND EXISTS (SELECT 1 FROM messenger.msg_erasure_executions job
                WHERE job.erasure_job_id = (SELECT NULLIF(pg_catalog.current_setting('messenger.erasure_job', true), '')::uuid)
                    AND job.lease_token = (SELECT NULLIF(pg_catalog.current_setting('messenger.erasure_lease', true), '')::uuid)
                    AND job.company_id = (SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)
                    AND job.status = 'running'
                    AND job.lease_until > statement_timestamp())
            SQL;
        $company = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)";

        foreach (self::ERASURE_TABLES as $table => $commands) {
            $scope = "company_id = {$company} AND {$binding}";
            foreach ($commands as $command) {
                $policy = 'subject_erasure_'.strtolower($command);
                $check = $command === 'UPDATE' ? "WITH CHECK ({$scope})" : '';
                $db->unprepared("CREATE POLICY {$policy} ON {$table} FOR {$command} TO messenger_worker USING ({$scope}) {$check};");
                if ($command === 'DELETE') {
                    $db->unprepared("GRANT {$command} ON {$table} TO messenger_worker;");
                }
            }
        }

        $db->unprepared("CREATE POLICY subject_erasure_delete ON messenger.msg_attachment_intents FOR DELETE TO messenger_worker
            USING (company_id = {$company} AND {$binding});
            GRANT DELETE ON messenger.msg_attachment_intents TO messenger_worker;");
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        foreach (self::ERASURE_TABLES as $table => $commands) {
            foreach ($commands as $command) {
                $policy = 'subject_erasure_'.strtolower($command);
                $db->unprepared("DROP POLICY IF EXISTS {$policy} ON {$table};");
                if ($command === 'DELETE' && $table !== 'messenger.msg_entity_subscriptions') {
                    $db->unprepared("REVOKE DELETE ON {$table} FROM messenger_worker;");
                }
            }
        }

        $db->unprepared(<<<'SQL'
            DROP POLICY IF EXISTS subject_erasure_delete ON messenger.msg_attachment_intents;
            REVOKE DELETE ON messenger.msg_attachment_intents FROM messenger_worker;
            DROP TABLE IF EXISTS messenger.msg_erasure_executions;
            SQL);
    }
};
