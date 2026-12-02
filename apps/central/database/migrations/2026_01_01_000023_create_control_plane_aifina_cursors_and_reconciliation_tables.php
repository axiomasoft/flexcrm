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
            CREATE TABLE billing.cp_aifina_export_cursors (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                installation_ref text NOT NULL,
                seller_ref text NOT NULL,
                environment text NOT NULL,
                consumer_id text NOT NULL DEFAULT 'aifina_gl_primary',
                last_exported_seq bigint NOT NULL DEFAULT 0,
                last_acked_seq bigint NOT NULL DEFAULT 0 CHECK (last_acked_seq BETWEEN 0 AND last_exported_seq),
                last_fact_ref text,
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (installation_ref, seller_ref, environment, consumer_id)
            );

            CREATE TABLE billing.cp_aifina_reconciliation_runs (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                installation_ref text NOT NULL,
                seller_ref text NOT NULL,
                environment text NOT NULL,
                period_start date NOT NULL,
                period_end date NOT NULL CHECK (period_end >= period_start),
                watermark_seq bigint NOT NULL CHECK (watermark_seq >= 0),
                currency_code char(3) NOT NULL DEFAULT 'RUB',
                ar_open_62_01_minor bigint NOT NULL CHECK (ar_open_62_01_minor >= 0),
                gl_open_62_01_minor bigint NOT NULL CHECK (gl_open_62_01_minor >= 0),
                ar_advances_62_02_minor bigint NOT NULL CHECK (ar_advances_62_02_minor >= 0),
                gl_advances_62_02_minor bigint NOT NULL CHECK (gl_advances_62_02_minor >= 0),
                delta_62_01_minor bigint GENERATED ALWAYS AS (ar_open_62_01_minor - gl_open_62_01_minor) STORED,
                delta_62_02_minor bigint GENERATED ALWAYS AS (ar_advances_62_02_minor - gl_advances_62_02_minor) STORED,
                status text NOT NULL CHECK (status IN ('matched', 'mismatch', 'resolved')),
                break_diagnostics jsonb NOT NULL CHECK (jsonb_typeof(break_diagnostics) = 'array'),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (status <> 'matched' OR (
                    delta_62_01_minor = 0 AND delta_62_02_minor = 0 AND break_diagnostics = '[]'::jsonb
                ))
            );
            CREATE INDEX cp_aifina_reconciliation_lookup ON billing.cp_aifina_reconciliation_runs
                (installation_ref, seller_ref, environment, period_start, period_end, watermark_seq DESC, created_at DESC, id DESC);

            CREATE TABLE billing.cp_aifina_facts (
                installation_ref text NOT NULL,
                seller_ref text NOT NULL,
                environment text NOT NULL,
                seq bigint GENERATED ALWAYS AS IDENTITY,
                source_fact_ref text NOT NULL,
                native_fact_ref text NOT NULL,
                payload jsonb NOT NULL,
                PRIMARY KEY (installation_ref, seller_ref, environment, seq),
                UNIQUE (installation_ref, seller_ref, environment, source_fact_ref),
                UNIQUE (installation_ref, seller_ref, environment, native_fact_ref)
            );

            GRANT SELECT ON billing.cp_aifina_facts, billing.cp_aifina_reconciliation_runs TO cp_runtime, cp_worker;
            GRANT INSERT ON billing.cp_aifina_facts, billing.cp_aifina_reconciliation_runs TO cp_worker;
            GRANT SELECT, INSERT ON billing.cp_aifina_export_cursors TO cp_runtime, cp_worker;
            GRANT UPDATE (last_exported_seq, last_acked_seq, last_fact_ref, updated_at)
                ON billing.cp_aifina_export_cursors TO cp_runtime, cp_worker;
            SQL);

        $scope = <<<'SQL'
            installation_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.installation_ref', true), ''))
            AND seller_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.seller_ref', true), ''))
            AND environment = (SELECT NULLIF(pg_catalog.current_setting('billium.environment', true), ''))
            SQL;
        foreach (['cp_aifina_export_cursors', 'cp_aifina_reconciliation_runs', 'cp_aifina_facts'] as $table) {
            $allowUpdate = $table === 'cp_aifina_export_cursors';
            $updExpr = $allowUpdate ? $scope : 'false';
            $db->unprepared(<<<SQL
                REVOKE ALL ON billing.{$table} FROM PUBLIC;
                GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE billing.{$table} TO cp_maintenance;
                ALTER TABLE billing.{$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY {$table}_select ON billing.{$table} AS PERMISSIVE FOR SELECT TO cp_runtime, cp_worker USING ({$scope});
                CREATE POLICY {$table}_insert ON billing.{$table} AS PERMISSIVE FOR INSERT TO cp_runtime, cp_worker WITH CHECK ({$scope});
                CREATE POLICY {$table}_update ON billing.{$table} AS PERMISSIVE FOR UPDATE TO cp_runtime, cp_worker USING ({$updExpr}) WITH CHECK ({$updExpr});
                CREATE POLICY {$table}_delete ON billing.{$table} AS PERMISSIVE FOR DELETE TO cp_runtime, cp_worker USING (false);
                CREATE POLICY {$table}_maint ON billing.{$table} AS PERMISSIVE FOR ALL TO cp_maintenance USING (true) WITH CHECK (true);
                SQL);
        }
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $this->asOwner()->unprepared(
            'DROP TABLE billing.cp_aifina_export_cursors, billing.cp_aifina_reconciliation_runs, billing.cp_aifina_facts',
        );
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
            throw new RuntimeException('AiFina export requires a PostgreSQL 19 control-plane migration as cp_migrator.');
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
