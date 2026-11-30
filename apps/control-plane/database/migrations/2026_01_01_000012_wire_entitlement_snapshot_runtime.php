<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__, 4).'/modules/control-plane/Entitlements/src/Infrastructure/Database/MigrationSession.php';

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            CREATE FUNCTION entitlements.initialize_snapshot_authority(tariff_space uuid, operation uuid, account uuid)
                RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                authority jsonb := '{"namespace":"flexcrm","type":"authority","external_id":"global_identity"}';
                subject_key text := '{"external_id":"provisioning","namespace":"flexcrm","type":"service"}';
                stream jsonb := jsonb_build_object('namespace', 'flexcrm', 'type', 'account', 'external_id', account);
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM provisioning.cp_provisioning_sagas AS s
                    JOIN provisioning.cp_accounts AS a ON a.id = s.account_id
                    WHERE s.operation_id = operation AND s.account_id = account
                      AND s.state IN ('RECEIVED', 'QUOTA_RESERVED') AND a.status = 'provisioning' AND a.deleted_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'Snapshot authority requires a durable provisioning intent' USING ERRCODE = '42501';
                END IF;

                INSERT INTO entitlements.trf_authority_heads
                    (space_id, authority_ref, stream_scope_ref, head_kind, scope_key, epoch,
                     observed_through, stream_gap, blocked, proof_policy_version)
                VALUES
                    (tariff_space, authority, stream, 'stream', '*', 1, 1, false, false, '1'),
                    (tariff_space, authority, stream, 'subject', subject_key, 1, 1, false, false, '1')
                ON CONFLICT DO NOTHING;
            END
            $$;
            REVOKE ALL ON FUNCTION entitlements.initialize_snapshot_authority(uuid, uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION entitlements.initialize_snapshot_authority(uuid, uuid, uuid) TO cp_worker;

            GRANT EXECUTE ON FUNCTION entitlements.trf_ref_key(jsonb) TO cp_runtime;
            GRANT UPDATE (policy_epoch, last_policy_recorded_at) ON entitlements.trf_spaces TO cp_runtime;
            GRANT UPDATE (id) ON entitlements.trf_plan_versions TO cp_runtime;
            GRANT INSERT ON entitlements.trf_assignments, entitlements.trf_assignment_revisions TO cp_runtime;
            GRANT UPDATE (known, closed_by_revision) ON entitlements.trf_assignment_revisions TO cp_runtime;
            GRANT INSERT ON entitlements.trf_commands TO cp_runtime;
            GRANT UPDATE (result_code, result_ref, result_body, recorded_at, policy_epoch) ON entitlements.trf_commands TO cp_runtime;
            GRANT INSERT, UPDATE ON entitlements.cp_entitlement_epoch_heads TO cp_runtime;
            GRANT INSERT ON entitlements.cp_entitlement_snapshots TO cp_runtime;
            GRANT UPDATE (payload_jcs, payload_sha256, key_id, ed25519_sig, issued_at, expires_at, stale_until)
                ON entitlements.cp_entitlement_snapshots TO cp_runtime, cp_worker;
            GRANT SELECT, INSERT ON entitlements.cp_entitlement_outbox TO cp_runtime;
            GRANT UPDATE (published_at) ON entitlements.cp_entitlement_outbox TO cp_runtime;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            DROP FUNCTION entitlements.initialize_snapshot_authority(uuid, uuid, uuid);
            REVOKE EXECUTE ON FUNCTION entitlements.trf_ref_key(jsonb) FROM cp_runtime;
            REVOKE UPDATE (policy_epoch, last_policy_recorded_at) ON entitlements.trf_spaces FROM cp_runtime;
            REVOKE UPDATE (id) ON entitlements.trf_plan_versions FROM cp_runtime;
            REVOKE INSERT ON entitlements.trf_assignments, entitlements.trf_assignment_revisions FROM cp_runtime;
            REVOKE UPDATE (known, closed_by_revision) ON entitlements.trf_assignment_revisions FROM cp_runtime;
            REVOKE INSERT ON entitlements.trf_commands FROM cp_runtime;
            REVOKE UPDATE (result_code, result_ref, result_body, recorded_at, policy_epoch) ON entitlements.trf_commands FROM cp_runtime;
            REVOKE INSERT, UPDATE ON entitlements.cp_entitlement_epoch_heads FROM cp_runtime;
            REVOKE INSERT ON entitlements.cp_entitlement_snapshots FROM cp_runtime;
            REVOKE UPDATE (payload_jcs, payload_sha256, key_id, ed25519_sig, issued_at, expires_at, stale_until)
                ON entitlements.cp_entitlement_snapshots FROM cp_runtime, cp_worker;
            REVOKE SELECT, INSERT ON entitlements.cp_entitlement_outbox FROM cp_runtime;
            REVOKE UPDATE (published_at) ON entitlements.cp_entitlement_outbox FROM cp_runtime;
            RESET ROLE;
            SQL);
    }
};
