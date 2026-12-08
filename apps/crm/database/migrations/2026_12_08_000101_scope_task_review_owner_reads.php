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
        $role = RlsPolicyBuilder::gucUuidExpr('flexcrm.active_role_id');

        // An account-wide role still needs an active assignment in the selected, visible company.
        $db->unprepared(<<<SQL
            CREATE POLICY tsk_review_active_role ON access.roles FOR SELECT TO crm_core_owner USING (
                account_id = $account AND id = $role AND (company_id IS NULL OR company_id = $company)
                AND NOT is_archived AND deleted_at IS NULL
                AND EXISTS (
                    SELECT 1 FROM access.user_role_assignments AS a
                    WHERE a.company_id = $company AND a.role_id = $role
                      AND a.principal_type = 'user' AND a.principal_id = $actor
                      AND a.revoked_at IS NULL AND (a.expires_at IS NULL OR a.expires_at > statement_timestamp())
                )
            );
            CREATE POLICY tsk_review_active_grants ON access.role_permissions FOR SELECT TO crm_core_owner USING (
                account_id = $account AND role_id = $role AND (company_id IS NULL OR company_id = $company)
                AND permission_key IN ('tsk.task.accept', 'tasks.task.accept')
                AND EXISTS (SELECT 1 FROM access.roles AS r WHERE r.id = $role)
            );
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared(<<<'SQL'
            DROP POLICY tsk_review_active_grants ON access.role_permissions;
            DROP POLICY tsk_review_active_role ON access.roles;
            SQL);
    }
};
