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
    protected function targetSchema(): string { return 'workflows'; }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]{16,32}|acc_[0-9a-f]{16}_sim_[0-9a-f]{8}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE VIEW workflows.signing_register WITH (security_invoker = true) AS
            SELECT company_id, id, subject_type, subject_id, state, registration_scope_id,
                registration_series, registration_year, registration_no, issued_at
            FROM workflows.signing_envelopes WHERE issued_at IS NOT NULL;

            REVOKE ALL ON workflows.signing_register FROM PUBLIC, crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT SELECT ON workflows.signing_register TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
        SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP VIEW IF EXISTS workflows.signing_register;');
    }
};
