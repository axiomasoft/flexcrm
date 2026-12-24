<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'commerce'; }
    protected function allowedDatabasePattern(): string { return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/'; }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $predicate = 'company_id = '.RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id')
            .' AND company_id = ANY('.RlsPolicyBuilder::gucUuidArrayExpr('flexcrm.visible_company_ids').')';

        foreach (['stock_documents', 'stock_document_lines'] as $table) {
            $db->unprepared("DROP POLICY IF EXISTS {$table}_scope ON commerce.{$table}");
            $rls->forTable($table, $table.'_scope')
                ->forRuntimeRoles(['crm_core_runtime', 'crm_core_worker'])
                ->allowDelete(false)
                ->withCustomPredicates($predicate, $predicate, $predicate, $predicate, 'FALSE')
                ->applyToTable();
        }
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Keep the command-specific policies during a rolling application rollback.
    }
};
