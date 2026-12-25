<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 4).'/modules/central/Entitlements/src/Infrastructure/Database/MigrationSession.php';

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);

        $db->unprepared(<<<'SQL'
            CREATE TABLE entitlements.trf_delivery_receipts (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                scope_digest text NOT NULL CHECK (scope_digest ~ '^[0-9a-f]{64}$'),
                recipient_ref text NOT NULL CHECK (recipient_ref <> ''),
                outbox_id uuid NOT NULL,
                out_seq numeric(38,0) NOT NULL CHECK (out_seq > 0),
                line_key text NOT NULL CHECK (line_key <> ''),
                export_revision numeric(38,0) NOT NULL CHECK (export_revision > 0),
                committed_digest text NOT NULL CHECK (committed_digest ~ '^[0-9a-f]{64}$'),
                receipt_ref text CHECK (receipt_ref <> ''),
                conflicted boolean NOT NULL DEFAULT false,
                conflict_reason text CHECK (conflict_reason <> ''),
                conflict_digest text CHECK (conflict_digest ~ '^[0-9a-f]{64}$'),
                conflict_receipt_ref text CHECK (conflict_receipt_ref <> ''),
                recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                conflicted_at timestamptz,
                PRIMARY KEY (space_id, scope_digest, outbox_id),
                UNIQUE (space_id, scope_digest, window_id, out_seq),
                FOREIGN KEY (space_id, window_id) REFERENCES entitlements.trf_stream_windows(space_id, id),
                FOREIGN KEY (space_id, outbox_id) REFERENCES entitlements.trf_outbox(space_id, id),
                CHECK (
                    (conflicted = false AND receipt_ref IS NOT NULL AND conflict_reason IS NULL
                        AND conflict_digest IS NULL AND conflict_receipt_ref IS NULL AND conflicted_at IS NULL)
                    OR (conflicted = true AND conflict_reason IS NOT NULL AND conflicted_at IS NOT NULL)
                )
            );
            CREATE INDEX trf_delivery_receipts_window
                ON entitlements.trf_delivery_receipts (space_id, window_id, scope_digest, out_seq);
            CREATE FUNCTION entitlements.trf_guard_delivery_receipt_update() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
            BEGIN
                IF OLD.conflicted = true
                    OR NEW.conflicted = false
                    OR ROW(OLD.space_id, OLD.window_id, OLD.scope_digest, OLD.recipient_ref, OLD.outbox_id, OLD.out_seq,
                        OLD.line_key, OLD.export_revision, OLD.committed_digest, OLD.recorded_at)
                        IS DISTINCT FROM ROW(NEW.space_id, NEW.window_id, NEW.scope_digest, NEW.recipient_ref, NEW.outbox_id, NEW.out_seq,
                        NEW.line_key, NEW.export_revision, NEW.committed_digest, NEW.recorded_at)
                    OR (OLD.receipt_ref IS NOT NULL AND OLD.receipt_ref IS DISTINCT FROM NEW.receipt_ref) THEN
                    RAISE EXCEPTION 'Delivery receipts are immutable once recorded; only a first conflict mark is allowed' USING ERRCODE = '55000';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER trf_delivery_receipts_guard BEFORE UPDATE ON entitlements.trf_delivery_receipts
                FOR EACH ROW EXECUTE FUNCTION entitlements.trf_guard_delivery_receipt_update();
            CREATE TRIGGER trf_delivery_receipts_immutable BEFORE DELETE OR TRUNCATE ON entitlements.trf_delivery_receipts
                FOR EACH STATEMENT EXECUTE FUNCTION entitlements.trf_usage_append_only();

            REVOKE ALL ON entitlements.trf_delivery_receipts FROM PUBLIC;
            REVOKE EXECUTE ON FUNCTION entitlements.trf_guard_delivery_receipt_update() FROM PUBLIC;
            GRANT SELECT, INSERT ON entitlements.trf_delivery_receipts TO cp_worker;
            GRANT UPDATE (conflicted, conflict_reason, conflict_digest, conflict_receipt_ref, conflicted_at)
                ON entitlements.trf_delivery_receipts TO cp_worker;
            GRANT SELECT ON entitlements.trf_delivery_receipts TO flexcrm_archiver, flexcrm_replicator;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        $connection = $this->getConnection() ?? 'control_plane';
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        MigrationSession::enter($db);

        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS entitlements.trf_delivery_receipts;
            DROP FUNCTION IF EXISTS entitlements.trf_guard_delivery_receipt_update();
            RESET ROLE;
            SQL);
    }
};
