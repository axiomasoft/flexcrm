<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\AclProjectionSchema;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\LegalHoldSchema;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Schema\NodeClosureSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'files';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'office_files_owner';
    }

    protected function targetSchema(): string
    {
        return 'files';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }


    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db = $this->assertPg19Connection($db);
        NodeClosureSchema::create($db);
        AclProjectionSchema::create($db);
        LegalHoldSchema::create($db);

        $db->statement("SET LOCAL flexcrm.company_mode = 'system'");
        NodeClosureSchema::backfill($db);

        $this->protect($db, $rls, 'v_node_ancestors', 'tenant_id', ['office_files_runtime', 'office_files_worker']);
        foreach (AclProjectionSchema::TABLES as $table) {
            $this->protect($db, $rls, $table, 'company_id', ['office_files_worker']);
        }
        $this->protect($db, $rls, 'doc_legal_holds', 'company_id', ['office_files_runtime', 'office_files_worker'], insertOnly: true);
        $db->statement('ALTER TABLE files.doc_legal_holds ADD CONSTRAINT chk_legal_hold_sod CHECK (released_by_user_id <> placed_by_user_id)');
        LegalHoldSchema::createLifecycle($db);
        $eventsCompany = "company_id = ".RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id');
        $deny = sprintf('false AND %s IS NOT NULL', RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id'));
        $rls->forTable('doc_legal_holds_events', 'p_doc_legal_hold_events')
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id')
            ->appendOnlyWorm()
            ->withCustomPredicates(
                select: $eventsCompany,
                insert: $eventsCompany,
                updateUsing: $deny,
                updateCheck: $deny,
                delete: $deny,
            )
            ->applyToTable();
        $db->statement('GRANT SELECT ON TABLE files.doc_legal_holds_events TO flexcrm_archiver, flexcrm_replicator');
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db = $this->assertPg19Connection($db);
        LegalHoldSchema::drop($db);
        $db->statement('DROP TRIGGER trg_guard_entity_acl_epoch ON files.v_drives');
        $db->statement('DROP FUNCTION files.trg_guard_entity_acl_epoch()');
        $db->statement('ALTER TABLE files.v_drives DROP COLUMN acl_sync_epoch');
        foreach (array_reverse(AclProjectionSchema::TABLES) as $table) {
            $db->statement("DROP TABLE files.{$table}");
        }
        NodeClosureSchema::drop($db);
    }

    private function assertPg19Connection(ConnectionInterface $db): Connection
    {
        if (!$db instanceof Connection || $db->getDriverName() !== 'pgsql' || $db->transactionLevel() < 1
            || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')") < 190000) {
            throw new RuntimeException('Vault ACL changes require a PostgreSQL 19 migration transaction.');
        }
        $db->statement('SET LOCAL ROLE office_files_owner');
        $db->statement('SET LOCAL search_path TO pg_catalog, files, ext, pg_temp');

        return $db;
    }

    /**
     * @param  list<string>  $writers
     */
    private function protect(Connection $db, RlsPolicyBuilder $rls, string $table, string $column, array $writers, bool $insertOnly = false): void
    {
        $relation = 'files.'.$table;
        $read = sprintf('%s = ANY (%s)', $column, RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids'));
        $write = sprintf('%s = %s', $column, RlsPolicyBuilder::gucUuidFallbackExpr('flexcrm.active_company_id', 'flexcrm.company_id'));
        if ($column === 'tenant_id') {
            $dual = sprintf(' AND %s = %s', $column, RlsPolicyBuilder::gucUuidExpr('vaulter.tenant_id'));
            $read .= $dual;
            $write .= $dual;
        }

        $builder = $rls->forTable($table, 'p_'.$table)
            ->forRuntimeRoles(['office_files_runtime', 'office_files_worker'])
            ->withMaintenanceRole('office_files_maintenance')
            ->withDenyGuardGuc('flexcrm.account_id');

        if ($insertOnly) {
            $deny = sprintf('false AND %s IS NOT NULL', RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id'));
            $builder = $builder
                ->appendOnlyWorm()
                ->withCustomPredicates(
                    select: $read,
                    insert: $write,
                    updateUsing: $deny,
                    updateCheck: $deny,
                    delete: $deny,
                );
        } else {
            $builder = $builder
                ->readOnlyForRuntime($writers, allowDelete: true)
                ->withCustomPredicates(
                    select: $read,
                    insert: $write,
                    updateUsing: $write,
                    updateCheck: $write,
                    delete: $write,
                );
        }

        $builder->applyToTable();
        $db->statement("GRANT SELECT ON {$relation} TO flexcrm_archiver, flexcrm_replicator");
        $db->statement("GRANT SELECT, INSERT ON {$relation} TO office_files_migrator");
        if (!$insertOnly) {
            $db->statement("GRANT UPDATE, DELETE ON {$relation} TO office_files_migrator");
        }
    }
};
