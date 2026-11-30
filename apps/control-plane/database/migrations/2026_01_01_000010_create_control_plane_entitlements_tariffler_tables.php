<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

$module = dirname(__DIR__, 4).'/modules/control-plane/Entitlements/src/Infrastructure/Database';
require_once $module.'/MigrationSession.php';

return new class([
    require $module.'/Sql/catalog.php',
    require $module.'/Sql/catalog-triggers.php',
    require $module.'/Sql/funding.php',
    require $module.'/Sql/reservations.php',
    require $module.'/Sql/usage.php',
    require $module.'/Sql/delivery.php',
    require $module.'/Sql/occupancy.php',
    require $module.'/Sql/sponsorship.php',
]) extends Migration
{
    protected $connection = 'control_plane';

    /** @param list<string> $ddl */
    public function __construct(private readonly array $ddl) {}

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);

        $db->unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS entitlements AUTHORIZATION cp_owner;
            CREATE SCHEMA IF NOT EXISTS ext AUTHORIZATION cp_owner;
            DO $guard$
            BEGIN
                IF NOT EXISTS (
                    SELECT FROM pg_catalog.pg_namespace
                    WHERE nspname = 'entitlements' AND nspowner = 'cp_owner'::regrole
                ) THEN
                    RAISE EXCEPTION 'The entitlements schema must be owned by cp_owner';
                END IF;
                IF pg_catalog.has_schema_privilege('cp_runtime', 'entitlements', 'CREATE')
                    OR pg_catalog.has_schema_privilege('cp_worker', 'entitlements', 'CREATE') THEN
                    RAISE EXCEPTION 'Entitlements runtime roles must lack schema CREATE';
                END IF;
            END;
            $guard$;

            REVOKE ALL ON SCHEMA entitlements, ext FROM PUBLIC;
            GRANT USAGE ON SCHEMA entitlements
                TO cp_runtime, cp_worker, cp_maintenance, cp_migrator, flexcrm_archiver, flexcrm_replicator;
            GRANT USAGE ON SCHEMA ext TO cp_runtime, cp_worker, cp_maintenance, cp_migrator;
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
            DO $guard$
            BEGIN
                IF NOT EXISTS (
                    SELECT FROM pg_catalog.pg_extension AS e
                    JOIN pg_catalog.pg_namespace AS n ON n.oid = e.extnamespace
                    WHERE e.extname = 'btree_gist' AND n.nspname = 'ext'
                ) THEN
                    RAISE EXCEPTION 'btree_gist must be installed in ext';
                END IF;
            END;
            $guard$;

            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA entitlements
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_owner IN SCHEMA entitlements
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SQL);

        foreach ($this->ddl as $sql) {
            $db->unprepared($sql);
        }

        $db->unprepared(<<<'SQL'
            REVOKE ALL ON ALL TABLES IN SCHEMA entitlements FROM PUBLIC;
            REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA entitlements FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION entitlements.trf_ref_key(jsonb) TO cp_worker, cp_maintenance;

            GRANT SELECT ON trf_spaces, trf_commands, trf_authority_heads, trf_plans, trf_features,
                trf_plan_versions, trf_plan_terms, trf_assignments, trf_assignment_revisions, trf_overrides,
                trf_coverages TO cp_runtime;
            GRANT SELECT ON ALL TABLES IN SCHEMA entitlements TO cp_worker;
            GRANT INSERT, UPDATE ON trf_spaces, trf_plans, trf_features, trf_plan_versions, trf_plan_terms,
                trf_assignments, trf_assignment_revisions, trf_overrides, trf_coverages, trf_meters, trf_pools,
                trf_pool_bindings, trf_consents, trf_pool_balances, trf_grants, trf_binding_windows,
                trf_consent_windows, trf_reservations, trf_stream_windows, trf_window_work, trf_window_sources,
                trf_source_attestations, trf_outbox_sequences, trf_seat_allocations, trf_window_series,
                trf_pool_binding_pools, trf_capacity_allocations TO cp_worker;
            GRANT INSERT ON trf_movements, trf_decision_snapshots, trf_reservation_parts,
                trf_usage_revisions, trf_usage_allocations, trf_resolutions, trf_source_inputs, trf_outbox,
                trf_window_manifests, trf_gauge_samples TO cp_worker;
            GRANT DELETE ON trf_plan_terms, trf_window_work TO cp_worker;
            GRANT UPDATE (ack_digest, ack_receipt, ack_conflicted) ON trf_outbox TO cp_worker;

            GRANT SELECT, UPDATE ON trf_spaces TO cp_maintenance;
            GRANT SELECT, INSERT ON trf_commands TO cp_maintenance, cp_worker;
            GRANT UPDATE (result_code, result_ref, result_body, recorded_at, policy_epoch)
                ON trf_commands TO cp_maintenance, cp_worker;
            GRANT SELECT, INSERT, UPDATE ON trf_authority_heads TO cp_maintenance;

            RESET ROLE;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_migrator IN SCHEMA entitlements
                GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
            ALTER DEFAULT PRIVILEGES FOR ROLE cp_migrator IN SCHEMA entitlements
                GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    public function down(): void
    {
        $connection = $this->getConnection();
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        MigrationSession::enter($db);

        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS
                entitlements.trf_coverages, entitlements.trf_capacity_allocations, entitlements.trf_pool_binding_pools, entitlements.trf_window_series,
                entitlements.trf_gauge_samples, entitlements.trf_seat_allocations, entitlements.trf_window_manifests, entitlements.trf_outbox, entitlements.trf_outbox_sequences,
                entitlements.trf_source_attestations, entitlements.trf_source_inputs, entitlements.trf_window_sources, entitlements.trf_resolutions, entitlements.trf_usage_allocations,
                entitlements.trf_usage_revisions, entitlements.trf_window_work, entitlements.trf_stream_windows, entitlements.trf_reservation_parts, entitlements.trf_reservations,
                entitlements.trf_decision_snapshots, entitlements.trf_movements, entitlements.trf_consent_windows, entitlements.trf_binding_windows, entitlements.trf_grants,
                entitlements.trf_pool_balances, entitlements.trf_consents, entitlements.trf_pool_bindings, entitlements.trf_pools, entitlements.trf_meters, entitlements.trf_overrides,
                entitlements.trf_assignment_revisions, entitlements.trf_assignments, entitlements.trf_plan_terms, entitlements.trf_plan_versions, entitlements.trf_features,
                entitlements.trf_plans, entitlements.trf_authority_heads, entitlements.trf_commands, entitlements.trf_spaces;
            DROP FUNCTION IF EXISTS entitlements.trf_guard_outbox_ack(), entitlements.trf_guard_source_attestation_update(), entitlements.trf_usage_append_only(),
                entitlements.trf_check_usage_split(), entitlements.trf_movements_check_transfer(), entitlements.trf_movements_append_only(),
                entitlements.trf_lock_override_feature(), entitlements.trf_guard_feature_definition(), entitlements.trf_guard_plan_truncate(),
                entitlements.trf_guard_plan_term(), entitlements.trf_guard_plan_version(), entitlements.trf_ref_key(jsonb);
            RESET ROLE;
            SQL);
    }
};
