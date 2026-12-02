<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = $this->asOwner();
        $db->unprepared(<<<'SQL'
            CREATE TABLE billing.cp_tax_seller_profiles (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                seller_ref text NOT NULL CHECK (seller_ref <> ''),
                environment text NOT NULL CHECK (environment IN ('test', 'live')),
                inn varchar(12) NOT NULL CHECK (inn ~ '^[0-9]{10}([0-9]{2})?$'),
                kpp varchar(9),
                ogrn_or_ogrnip varchar(15),
                ogrnip_issued_date date,
                tax_system text NOT NULL CHECK (tax_system IN ('osno', 'usn_6', 'usn_15')),
                vat_regime text NOT NULL CHECK (vat_regime IN ('standard_22', 'usn_exempt', 'usn_vat_5', 'usn_vat_7')),
                software_registry_exempt boolean NOT NULL DEFAULT false,
                special_vat_start_quarter date,
                fiscalize_b2b_sbp boolean NOT NULL DEFAULT true,
                valid_period tstzrange NOT NULL CHECK (NOT isempty(valid_period)),
                EXCLUDE USING gist (
                    seller_ref ext.gist_text_ops WITH =, environment ext.gist_text_ops WITH =, valid_period WITH &&
                ),
                CHECK (tax_system <> 'osno' OR vat_regime = 'standard_22')
            );
            ALTER TABLE billing.cp_tax_seller_profiles ENABLE ROW LEVEL SECURITY;
            CREATE POLICY seller_tax_select ON billing.cp_tax_seller_profiles
                AS PERMISSIVE FOR SELECT TO cp_runtime, cp_worker
                USING (
                    seller_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.seller_ref', true), ''))
                    AND environment = (SELECT NULLIF(pg_catalog.current_setting('billium.environment', true), ''))
                );
            CREATE POLICY seller_tax_insert ON billing.cp_tax_seller_profiles
                AS PERMISSIVE FOR INSERT TO cp_runtime, cp_worker
                WITH CHECK (false);
            CREATE POLICY seller_tax_update ON billing.cp_tax_seller_profiles
                AS PERMISSIVE FOR UPDATE TO cp_runtime, cp_worker
                USING (false) WITH CHECK (false);
            CREATE POLICY seller_tax_delete ON billing.cp_tax_seller_profiles
                AS PERMISSIVE FOR DELETE TO cp_runtime, cp_worker
                USING (false);
            CREATE POLICY seller_tax_maint ON billing.cp_tax_seller_profiles
                AS PERMISSIVE FOR ALL TO cp_maintenance
                USING (true) WITH CHECK (true);
            REVOKE ALL ON billing.cp_tax_seller_profiles FROM PUBLIC;
            GRANT SELECT ON billing.cp_tax_seller_profiles TO cp_runtime, cp_worker;
            GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE billing.cp_tax_seller_profiles TO cp_maintenance;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $this->asOwner()->statement('DROP TABLE billing.cp_tax_seller_profiles');
    }

    private function asOwner(): Connection
    {
        $db = DB::connection($this->getConnection());
        if ($db->pretending() || $db->transactionLevel() !== 1 || $db->getDriverName() !== 'pgsql'
            || $db->scalar(<<<'SQL'
                SELECT pg_catalog.current_database() = ?
                    AND pg_catalog.current_setting('server_version_num')::integer / 10000 = 19
                    AND session_user = 'cp_migrator'
                    AND pg_catalog.pg_has_role(session_user, 'cp_owner', 'MEMBER')
                    AND pg_catalog.to_regclass('public.tenant_binding') IS NULL
                SQL, [$db->getDatabaseName()], false) !== true) {
            throw new RuntimeException('Seller tax profiles require a PostgreSQL 19 control-plane migration as cp_migrator.');
        }
        $db->unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            SQL);

        return $db;
    }
};
