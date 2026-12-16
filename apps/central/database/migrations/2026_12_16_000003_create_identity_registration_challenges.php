<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'control_plane';

    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            SET LOCAL lock_timeout = '2s';

            CREATE TABLE identity.cp_registration_challenges (
                id uuid PRIMARY KEY,
                token_digest text NOT NULL UNIQUE CHECK (token_digest ~ '^[0-9a-f]{64}$'),
                ciphertext text,
                expires_at timestamptz NOT NULL,
                lease_id uuid,
                lease_until timestamptz,
                sent_at timestamptz,
                consumed_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CHECK ((lease_id IS NULL) = (lease_until IS NULL)),
                CHECK ((ciphertext IS NULL) = (consumed_at IS NOT NULL))
            );
            CREATE INDEX cp_registration_pending_delivery
                ON identity.cp_registration_challenges (created_at, id) WHERE sent_at IS NULL AND consumed_at IS NULL;
            CREATE INDEX cp_registration_expiry ON identity.cp_registration_challenges (expires_at);

            REVOKE ALL ON identity.cp_registration_challenges FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE, DELETE ON identity.cp_registration_challenges TO cp_runtime;
            GRANT SELECT, UPDATE, DELETE ON identity.cp_registration_challenges TO cp_worker;
            RESET ROLE;
        SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            DROP TABLE identity.cp_registration_challenges;
            RESET ROLE;
        SQL);
    }
};
