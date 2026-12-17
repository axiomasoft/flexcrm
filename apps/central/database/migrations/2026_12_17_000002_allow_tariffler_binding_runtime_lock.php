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
            CREATE FUNCTION entitlements.trf_reject_runtime_binding_update() RETURNS trigger
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS $guard$
            BEGIN
                IF session_user = 'cp_runtime' OR current_user = 'cp_runtime' THEN
                    RAISE EXCEPTION 'Runtime cannot update pool bindings' USING ERRCODE = '42501';
                END IF;
                RETURN NULL;
            END
            $guard$;
            REVOKE EXECUTE ON FUNCTION entitlements.trf_reject_runtime_binding_update() FROM PUBLIC;

            -- FOR NO KEY UPDATE needs UPDATE on one column. Reject even zero-row writes.
            CREATE TRIGGER trf_reject_runtime_binding_update_tg
                BEFORE UPDATE ON entitlements.trf_pool_bindings
                FOR EACH STATEMENT EXECUTE FUNCTION entitlements.trf_reject_runtime_binding_update();
            GRANT UPDATE (scope_mode) ON entitlements.trf_pool_bindings TO cp_runtime;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            REVOKE UPDATE (scope_mode) ON entitlements.trf_pool_bindings FROM cp_runtime;
            DROP TRIGGER trf_reject_runtime_binding_update_tg ON entitlements.trf_pool_bindings;
            DROP FUNCTION entitlements.trf_reject_runtime_binding_update();
            RESET ROLE;
            SQL);
    }
};
