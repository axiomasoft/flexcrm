<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\MigrationSession;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            CREATE TABLE entitlements.cp_billable_feed_checkpoints (
                installation_ref text NOT NULL CHECK (length(installation_ref) BETWEEN 1 AND 200),
                seller_ref text NOT NULL CHECK (length(seller_ref) BETWEEN 1 AND 200),
                environment text NOT NULL CHECK (environment IN ('test', 'live')),
                source_ref text NOT NULL CHECK (length(source_ref) BETWEEN 1 AND 200),
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                generation integer NOT NULL CHECK (generation > 0),
                watermark numeric(38,0) NOT NULL CHECK (watermark >= 0),
                observation_id bigint NOT NULL CHECK (observation_id > 0),
                PRIMARY KEY (installation_ref, seller_ref, environment, source_ref, space_id, window_id, generation),
                FOREIGN KEY (space_id, window_id, generation)
                    REFERENCES entitlements.trf_window_manifests (space_id, window_id, generation)
            );
            REVOKE ALL ON entitlements.cp_billable_feed_checkpoints FROM PUBLIC;
            GRANT SELECT, INSERT ON entitlements.cp_billable_feed_checkpoints TO cp_worker;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        $connection = $this->getConnection();
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        MigrationSession::enter($db);
        $db->unprepared('DROP TABLE entitlements.cp_billable_feed_checkpoints; RESET ROLE;');
    }
};
