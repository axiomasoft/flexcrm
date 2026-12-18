<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string { return 'files'; }
    public function ddlPhase(): string { return 'expand'; }
    protected function targetSchema(): string { return 'files'; }
    protected function ownerRole(): string { return 'office_files_owner'; }
    protected function allowedDatabasePattern(): string { return '/\A(?:acc_[0-9a-f]{32}|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/'; }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE files.directory_archive_fences (
                company_id uuid NOT NULL,
                object_type text NOT NULL CHECK (object_type IN ('company','role')),
                object_id uuid NOT NULL,
                archived_at timestamptz NOT NULL,
                revision bigint NOT NULL CHECK (revision >= 0),
                PRIMARY KEY(company_id,object_type,object_id)
            );
            ALTER TABLE files.directory_archive_fences ENABLE ROW LEVEL SECURITY;
            ALTER TABLE files.directory_archive_fences FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON files.directory_archive_fences FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE(archived_at,revision) ON files.directory_archive_fences TO office_files_worker;
            CREATE POLICY directory_archive_read ON files.directory_archive_fences FOR SELECT TO office_files_worker USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped'
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
            );
            CREATE POLICY directory_archive_insert ON files.directory_archive_fences FOR INSERT TO office_files_worker WITH CHECK (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped'
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
            );
            CREATE POLICY directory_archive_update ON files.directory_archive_fences FOR UPDATE TO office_files_worker USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped'
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
            ) WITH CHECK (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
                AND (SELECT pg_catalog.current_setting('flexcrm.company_mode',true))='scoped'
                AND company_id=(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id',true),'')::uuid)
            );
            CREATE POLICY directory_archive_deny_delete ON files.directory_archive_fences FOR DELETE TO office_files_worker USING (
                false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id',true),'')::uuid) IS NOT NULL
            );
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP TABLE files.directory_archive_fences');
    }
};
