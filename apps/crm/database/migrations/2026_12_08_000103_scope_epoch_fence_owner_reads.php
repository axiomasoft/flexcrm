<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function targetSchema(): string { return 'access'; }
    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $account = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $company = RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id');
        $actor = RlsPolicyBuilder::gucUuidExpr('flexcrm.actor_id');

        // Scope SECURITY DEFINER access.verify_epoch_fence_v1 reads & FOR SHARE locks under FORCE ROW LEVEL SECURITY.
        $db->unprepared(<<<SQL
            CREATE POLICY epoch_fence_owner_account_epochs ON access.acc_account_epochs FOR SELECT TO crm_core_owner USING (
                account_id = $account
            );
            CREATE POLICY epoch_fence_owner_account_epochs_share ON access.acc_account_epochs FOR UPDATE TO crm_core_owner USING (
                account_id = $account
            ) WITH CHECK (false);
            CREATE POLICY epoch_fence_owner_subject_epochs ON access.acc_subject_epochs FOR SELECT TO crm_core_owner USING (
                account_id = $account AND actor_id = $actor
            );
            CREATE POLICY epoch_fence_owner_subject_epochs_share ON access.acc_subject_epochs FOR UPDATE TO crm_core_owner USING (
                account_id = $account AND actor_id = $actor
            ) WITH CHECK (false);
            CREATE POLICY epoch_fence_owner_active_role_sessions ON access.active_role_sessions FOR SELECT TO crm_core_owner USING (
                account_id = $account AND user_id = $actor
                AND (bound_company_id IS NULL OR bound_company_id = $company)
            );
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP POLICY IF EXISTS epoch_fence_owner_active_role_sessions ON access.active_role_sessions;
            DROP POLICY IF EXISTS epoch_fence_owner_subject_epochs_share ON access.acc_subject_epochs;
            DROP POLICY IF EXISTS epoch_fence_owner_subject_epochs ON access.acc_subject_epochs;
            DROP POLICY IF EXISTS epoch_fence_owner_account_epochs_share ON access.acc_account_epochs;
            DROP POLICY IF EXISTS epoch_fence_owner_account_epochs ON access.acc_account_epochs;
            SQL);
    }
};
