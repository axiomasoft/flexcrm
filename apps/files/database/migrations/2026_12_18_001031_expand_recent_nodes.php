<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'files'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'office_files_owner'; }
    protected function targetSchema(): string { return 'files'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE files.recent_nodes (
                company_id uuid NOT NULL,
                id uuid NOT NULL DEFAULT uuidv7(),
                actor_id uuid NOT NULL,
                node_id uuid NOT NULL,
                opened_at timestamptz NOT NULL CHECK (isfinite(opened_at)),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (company_id, id),
                UNIQUE (company_id, actor_id, node_id)
            );
            CREATE INDEX recent_nodes_actor_idx ON files.recent_nodes (company_id, actor_id, opened_at DESC, id DESC);
            CREATE INDEX recent_nodes_node_idx ON files.recent_nodes (company_id, node_id);
            CREATE INDEX recent_nodes_expiry_idx ON files.recent_nodes (opened_at, company_id, id);
            SQL);
        $scope = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id').' IS NOT NULL'
            .' AND company_id = '.RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id')
            .' AND company_id = ANY('.RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids').')'
            .' AND company_id = '.RlsPolicyBuilder::gucUuidExpr('vaulter.tenant_id')
            .' AND actor_id = '.RlsPolicyBuilder::gucUuidExpr('flexcrm.actor_id');
        $rls->forTable('recent_nodes')->forRuntimeRoles(['office_files_runtime'])
            ->withMaintenanceRole('office_files_maintenance')->withCustomPredicates(
                select: $scope, insert: $scope, updateUsing: $scope, updateCheck: $scope, delete: $scope,
            )->applyToTable();
        $db->unprepared(<<<'SQL'
            CREATE POLICY recent_nodes_prune_select ON files.recent_nodes FOR SELECT TO office_files_owner
                USING (opened_at <= statement_timestamp() - interval '90 days');
            CREATE POLICY recent_nodes_prune_lock ON files.recent_nodes FOR UPDATE TO office_files_owner
                USING (opened_at <= statement_timestamp() - interval '90 days') WITH CHECK (false);
            CREATE POLICY recent_nodes_prune_delete ON files.recent_nodes FOR DELETE TO office_files_owner
                USING (opened_at <= statement_timestamp() - interval '90 days');
            CREATE FUNCTION files.prune_recent_nodes_v1() RETURNS integer
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $body$
                    WITH expired AS (
                        SELECT company_id, id FROM files.recent_nodes
                        WHERE opened_at <= statement_timestamp() - interval '90 days'
                        ORDER BY opened_at, company_id, id LIMIT 500 FOR UPDATE SKIP LOCKED
                    ), removed AS (
                        DELETE FROM files.recent_nodes r USING expired e
                        WHERE r.company_id = e.company_id AND r.id = e.id RETURNING 1
                    ) SELECT count(*)::integer FROM removed
                $body$;
            REVOKE ALL ON FUNCTION files.prune_recent_nodes_v1() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION files.prune_recent_nodes_v1() TO office_files_worker;
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Application rollback retains the additive schema and recent history.
    }
};
