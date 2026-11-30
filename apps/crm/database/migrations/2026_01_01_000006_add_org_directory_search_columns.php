<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant_direct';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        if (!$db->pretending() && ($db->transactionLevel() === 0 || $db->scalar(<<<'SQL'
            SELECT pg_catalog.current_database() = ?
                AND pg_catalog.current_setting('server_version_num')::int / 10000 = 19
                AND pg_catalog.to_regclass('public.tenant_binding') IS NOT NULL
            SQL, [$db->getDatabaseName()], false) !== true)) {
            throw new RuntimeException('Directory search columns require a PostgreSQL 19 tenant migration transaction.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            ALTER TABLE org.org_companies
                ADD COLUMN search_name_lower text GENERATED ALWAYS AS (pg_catalog.lower(name)) STORED,
                ADD COLUMN search_vector_public tsvector GENERATED ALWAYS AS (pg_catalog.to_tsvector('pg_catalog.simple', name)) STORED;
            ALTER TABLE org.org_departments
                ADD COLUMN search_name_lower text GENERATED ALWAYS AS (pg_catalog.lower(name)) STORED,
                ADD COLUMN search_vector_public tsvector GENERATED ALWAYS AS (pg_catalog.to_tsvector('pg_catalog.simple', name)) STORED;
            ALTER TABLE org.org_users
                ADD COLUMN search_name_lower text GENERATED ALWAYS AS (pg_catalog.lower(full_name)) STORED,
                ADD COLUMN search_vector_pii tsvector GENERATED ALWAYS AS (pg_catalog.to_tsvector('pg_catalog.simple', full_name)) STORED;
            CREATE INDEX idx_org_companies_search_vector ON org.org_companies USING gin (search_vector_public)
                WHERE deleted_at IS NULL;
            CREATE INDEX idx_org_departments_search_vector ON org.org_departments USING gin (search_vector_public)
                WHERE deleted_at IS NULL;
            CREATE INDEX idx_org_users_search_vector ON org.org_users USING gin (search_vector_pii)
                WHERE deleted_at IS NULL AND status = 'active';
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL ROLE crm_core_owner;
            ALTER TABLE org.org_users DROP COLUMN search_vector_pii, DROP COLUMN search_name_lower;
            ALTER TABLE org.org_departments DROP COLUMN search_vector_public, DROP COLUMN search_name_lower;
            ALTER TABLE org.org_companies DROP COLUMN search_vector_public, DROP COLUMN search_name_lower;
            SQL);
    }
};
