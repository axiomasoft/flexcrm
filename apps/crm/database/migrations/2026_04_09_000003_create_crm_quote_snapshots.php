<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql';

    public function up(): void
    {
        DB::connection($this->connection)->unprepared(<<<'SQL'
            CREATE TABLE crm.crm_quote_snapshots (
                company_id uuid NOT NULL,
                deal_id uuid NOT NULL,
                quote_id uuid NOT NULL,
                quote_version integer NOT NULL CHECK (quote_version > 0),
                snapshot jsonb NOT NULL CHECK (jsonb_typeof(snapshot) = 'object'),
                PRIMARY KEY (company_id, deal_id, quote_id, quote_version),
                FOREIGN KEY (company_id, deal_id) REFERENCES crm.crm_deals (company_id, id) ON DELETE CASCADE
            );
            ALTER TABLE crm.crm_quote_snapshots ENABLE ROW LEVEL SECURITY;
            ALTER TABLE crm.crm_quote_snapshots FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON crm.crm_quote_snapshots FROM PUBLIC;
            GRANT SELECT, INSERT ON crm.crm_quote_snapshots TO crm_core_runtime, crm_core_worker;
            CREATE POLICY crm_quote_snapshot_company ON crm.crm_quote_snapshots TO crm_core_runtime, crm_core_worker
            USING (
                (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
            );
            SQL);
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('DROP TABLE crm.crm_quote_snapshots');
    }
};
