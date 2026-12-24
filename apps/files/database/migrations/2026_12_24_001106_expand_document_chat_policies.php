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
        $scope = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id').' IS NOT NULL'
            ." AND project_scope = 'document'"
            .' AND tenant_id = ('.RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id').')::text'
            .' AND tenant_id::uuid = ANY('.RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids').')'
            .' AND tenant_id = ('.RlsPolicyBuilder::gucUuidExpr('vaulter.tenant_id').')::text'
            ." AND owner_subject = ('org_user:' || (".RlsPolicyBuilder::gucUuidExpr('flexcrm.actor_id').')::text)';
        foreach (['sessions', 'messages', 'rules', 'summaries'] as $name) {
            $table = 'v_ai_chat_'.$name;
            $parent = "EXISTS (SELECT 1 FROM files.v_ai_chat_sessions s WHERE s.session_id = {$table}.session_id)";
            $predicate = match ($name) {
                'sessions' => $scope,
                'messages' => $parent,
                default => $scope.' AND '.$parent,
            };
            $db->unprepared("DROP POLICY IF EXISTS p_{$table}_owner ON files.{$table}");
            $rls->forTable($table, 'p_'.$table.'_owner')
                ->forRuntimeRoles(['office_files_runtime'])
                ->withCustomPredicates($predicate, $predicate, $predicate, $predicate, $predicate)
                ->applyToTable();
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Keep the command-specific policies during a rolling application rollback.
    }
};
