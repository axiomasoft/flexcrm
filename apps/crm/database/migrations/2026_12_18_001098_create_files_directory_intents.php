<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'crm'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function targetSchema(): string { return 'org'; }
    protected function ownerRole(): string { return 'crm_core_owner'; }
    protected function allowedDatabasePattern(): string { return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/'; }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE org.files_directory_intents (
                id uuid PRIMARY KEY,
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                user_id uuid NOT NULL,
                assignment_id uuid NOT NULL,
                role_id uuid NOT NULL,
                role_slug text NOT NULL CHECK (role_slug ~ '^[a-z][a-z0-9_]{1,63}$'),
                role_revision bigint NOT NULL CHECK (role_revision > 0),
                incarnation text NOT NULL,
                recovery_generation text NOT NULL,
                occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                published_at timestamptz,
                superseded_at timestamptz,
                UNIQUE (account_id, company_id, assignment_id),
                CHECK (published_at IS NULL OR superseded_at IS NULL)
            );
            CREATE INDEX files_directory_intents_pending ON org.files_directory_intents(company_id, id) WHERE published_at IS NULL AND superseded_at IS NULL;
            ALTER TABLE org.files_directory_intents ENABLE ROW LEVEL SECURITY;
            ALTER TABLE org.files_directory_intents FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON org.files_directory_intents FROM PUBLIC;
            GRANT INSERT ON org.files_directory_intents TO crm_core_maintenance;
            GRANT SELECT, UPDATE(published_at,superseded_at) ON org.files_directory_intents TO crm_core_worker;
            CREATE POLICY files_directory_initial_seed ON org.files_directory_intents FOR INSERT TO crm_core_maintenance WITH CHECK (
                account_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid)
                AND user_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id',true),'')::uuid)
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='system'
                AND (SELECT pg_catalog.current_setting('flexcrm.allow_system_seed',true))='on'
                AND published_at IS NULL AND superseded_at IS NULL
                AND EXISTS (SELECT 1 FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
                    AND b.owner_id='tenant-postgres' AND b.resource_ref='account:'||files_directory_intents.account_id::text
                    AND b.incarnation=files_directory_intents.incarnation AND b.recovery_generation=files_directory_intents.recovery_generation)
                AND EXISTS (SELECT 1 FROM access.acc_user_role_assignments a JOIN access.roles r ON r.id=a.role_id
                    JOIN org.org_company_members m ON m.company_id=a.company_id AND m.user_id=a.principal_id
                    WHERE a.id=files_directory_intents.assignment_id AND a.principal_type='user' AND a.principal_id=files_directory_intents.user_id
                      AND a.company_id=files_directory_intents.company_id AND a.revoked_at IS NULL AND m.deleted_at IS NULL
                      AND r.account_id=files_directory_intents.account_id AND r.id=files_directory_intents.role_id
                      AND r.slug=files_directory_intents.role_slug AND r.role_revision=files_directory_intents.role_revision
                      AND NOT r.is_archived AND r.deleted_at IS NULL)
            );
            CREATE POLICY files_directory_worker_read ON org.files_directory_intents FOR SELECT TO crm_core_worker USING (
                account_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid)
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped'
            );
            CREATE POLICY files_directory_worker_settle ON org.files_directory_intents FOR UPDATE TO crm_core_worker USING (
                account_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid)
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped' AND published_at IS NULL AND superseded_at IS NULL
            ) WITH CHECK (
                account_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid)
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped' AND ((published_at IS NULL) <> (superseded_at IS NULL))
            );
            CREATE POLICY files_directory_deny_delete ON org.files_directory_intents FOR DELETE TO crm_core_worker USING (
                false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
            );
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP TABLE org.files_directory_intents');
    }
};
