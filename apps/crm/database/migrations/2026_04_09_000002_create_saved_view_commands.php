<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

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
        return 'tasks';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE tasks.sys_saved_view_commands (
                workspace_id uuid NOT NULL,
                actor_id uuid NOT NULL,
                active_role_id uuid NOT NULL,
                command_key varchar(128) COLLATE "C" NOT NULL,
                input_hash char(64) NOT NULL,
                receipt jsonb NOT NULL,
                PRIMARY KEY (workspace_id, actor_id, active_role_id, command_key)
            );
            SQL);

        $scope = <<<'SQL'
            (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
            AND workspace_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')
            )::uuid)
            AND actor_id = (SELECT COALESCE(
                NULLIF(pg_catalog.current_setting('flexcrm.actor_user_id', true), ''),
                NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')
            )::uuid)
            AND active_role_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_role_id', true), '')::uuid)
            SQL;

        $rls->forTable('sys_saved_view_commands')
            ->forRuntimeRoles(['crm_core_runtime'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->appendOnlyWorm()
            ->withCustomPredicates(
                select: $scope,
                insert: $scope,
                updateUsing: $scope,
                updateCheck: $scope,
                delete: $scope,
            )
            ->applyToTable();

        $db->unprepared('GRANT SELECT ON TABLE tasks.sys_saved_view_commands TO flexcrm_archiver, flexcrm_replicator;');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS tasks.sys_saved_view_commands');
    }
};
