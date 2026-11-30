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
            -- Row locking requires an UPDATE privilege. The generated key cannot be assigned.
            GRANT UPDATE (authority_key) ON entitlements.trf_authority_heads TO cp_runtime, cp_worker;
            GRANT SELECT ON entitlements.trf_meters, entitlements.trf_pools, entitlements.trf_pool_balances,
                entitlements.trf_seat_allocations, entitlements.trf_capacity_allocations, entitlements.trf_gauge_samples,
                entitlements.trf_stream_windows, entitlements.trf_window_series, entitlements.trf_window_sources,
                entitlements.trf_source_inputs, entitlements.trf_source_attestations TO cp_runtime;
            GRANT UPDATE (id) ON entitlements.trf_pools TO cp_runtime;
            GRANT UPDATE (used) ON entitlements.trf_pool_balances TO cp_runtime;
            GRANT INSERT ON entitlements.trf_seat_allocations, entitlements.trf_capacity_allocations,
                entitlements.trf_movements, entitlements.trf_gauge_samples, entitlements.trf_source_inputs TO cp_runtime;
            GRANT UPDATE (released_at, release_key) ON entitlements.trf_seat_allocations TO cp_runtime;
            GRANT UPDATE (state, released_operation_key, released_at, version) ON entitlements.trf_capacity_allocations TO cp_runtime;
            GRANT UPDATE (dirty, pending_input_windows, revision_digest) ON entitlements.trf_window_series TO cp_runtime;
            GRANT UPDATE (status, dirty, series_revision_digest) ON entitlements.trf_stream_windows TO cp_runtime;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            REVOKE UPDATE (authority_key) ON entitlements.trf_authority_heads FROM cp_runtime, cp_worker;
            REVOKE SELECT ON entitlements.trf_meters, entitlements.trf_pools, entitlements.trf_pool_balances,
                entitlements.trf_seat_allocations, entitlements.trf_capacity_allocations, entitlements.trf_gauge_samples,
                entitlements.trf_stream_windows, entitlements.trf_window_series, entitlements.trf_window_sources,
                entitlements.trf_source_inputs, entitlements.trf_source_attestations FROM cp_runtime;
            REVOKE UPDATE (id) ON entitlements.trf_pools FROM cp_runtime;
            REVOKE UPDATE (used) ON entitlements.trf_pool_balances FROM cp_runtime;
            REVOKE INSERT ON entitlements.trf_seat_allocations, entitlements.trf_capacity_allocations,
                entitlements.trf_movements, entitlements.trf_gauge_samples, entitlements.trf_source_inputs FROM cp_runtime;
            REVOKE UPDATE (released_at, release_key) ON entitlements.trf_seat_allocations FROM cp_runtime;
            REVOKE UPDATE (state, released_operation_key, released_at, version) ON entitlements.trf_capacity_allocations FROM cp_runtime;
            REVOKE UPDATE (dirty, pending_input_windows, revision_digest) ON entitlements.trf_window_series FROM cp_runtime;
            REVOKE UPDATE (status, dirty, series_revision_digest) ON entitlements.trf_stream_windows FROM cp_runtime;
            RESET ROLE;
            SQL);
    }
};
