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

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $wireSql = (string) preg_replace(
            '/\bCREATE\s+POLICY\s+wire_account_isolation\b.*?;/is',
            '',
            (new WireCommandStore('messenger', 'msg_wire_commands', false))->schemaSql('flexcrm.account_id'),
        );
        $db->unprepared($wireSql);

        $wireScope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)";
        $rls->forTable('msg_wire_commands', 'msg_wire')
            ->forRuntimeRoles(['messenger_runtime', 'messenger_worker'])
            ->withMaintenanceRole('messenger_maintenance')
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

        $db->unprepared(<<<'SQL'
            REVOKE ALL ON TABLE messenger.msg_wire_commands FROM PUBLIC, messenger_worker;
            GRANT SELECT, INSERT, UPDATE ON TABLE messenger.msg_wire_commands TO messenger_runtime;
            GRANT SELECT ON TABLE messenger.msg_wire_commands TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->statement('DROP TABLE IF EXISTS messenger.msg_wire_commands');
    }
};
