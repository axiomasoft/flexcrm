<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Wire\Server\WireCommandStore;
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

    protected function targetSchema(): string
    {
        return 'org';
    }

    protected function ownerRole(): string
    {
        return 'crm_core_owner';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $wire = new WireCommandStore('org', 'org_rest_wire_commands', sharedControlDatabase: false);
        $sql = preg_replace('/\bCREATE\s+POLICY\s+wire_account_isolation\b.*?;/is',
            '', $wire->schemaSql('flexcrm.account_id'), 1, $policies);
        if ($sql === null || $policies !== 1) {
            throw new LogicException('Expected exactly one generic Wire row policy.');
        }
        $db->unprepared($sql);

        $rls->forTable('org_rest_wire_commands', 'org_rest_wire')
            ->forRuntimeRoles(['crm_core_runtime'])
            ->withMaintenanceRole('crm_core_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->accountScoped('account_id', 'flexcrm.account_id')
            ->allowDelete(false)
            ->applyToTable();

        $db->unprepared(<<<'SQL'
            REVOKE ALL ON TABLE org.org_rest_wire_commands FROM PUBLIC, crm_core_worker;
            REVOKE UPDATE, DELETE ON TABLE org.org_rest_wire_commands FROM crm_core_runtime;
            REVOKE INSERT, UPDATE, DELETE ON TABLE org.org_rest_wire_commands FROM crm_core_maintenance;
            GRANT UPDATE (created_at) ON TABLE org.org_rest_wire_commands TO crm_core_runtime;
            GRANT SELECT ON TABLE org.org_rest_wire_commands TO flexcrm_archiver, flexcrm_replicator;

            CREATE FUNCTION org.reject_rest_wire_command_update()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $function$
            BEGIN
                RAISE EXCEPTION USING ERRCODE = '42501', MESSAGE = 'org_rest_wire_command_update_denied';
            END;
            $function$;

            REVOKE ALL ON FUNCTION org.reject_rest_wire_command_update() FROM PUBLIC;
            CREATE TRIGGER org_rest_wire_command_update_denied
                BEFORE UPDATE ON org.org_rest_wire_commands
                FOR EACH STATEMENT
                EXECUTE FUNCTION org.reject_rest_wire_command_update();
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS org.org_rest_wire_commands');
        $db->statement('DROP FUNCTION IF EXISTS org.reject_rest_wire_command_update()');
    }
};
