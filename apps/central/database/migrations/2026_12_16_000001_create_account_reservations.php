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
            SET LOCAL lock_timeout = '2s';
            SET LOCAL statement_timeout = '60s';
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;

            DO $guard$
            BEGIN
                IF pg_catalog.current_setting('server_version_num')::integer / 10000 <> 19 THEN
                    RAISE EXCEPTION 'Control plane migrations require PostgreSQL 19';
                END IF;
            END;
            $guard$;

            CREATE TABLE provisioning.cp_account_reservations (
                order_line_id uuid PRIMARY KEY,
                order_id uuid NOT NULL,
                owner_identity_id uuid NOT NULL,
                account_id uuid NOT NULL UNIQUE DEFAULT pg_catalog.uuidv7(),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.now()
            );

            REVOKE ALL ON provisioning.cp_account_reservations FROM PUBLIC, cp_runtime, cp_worker;
            GRANT SELECT, INSERT (order_line_id, order_id, owner_identity_id)
                ON provisioning.cp_account_reservations TO cp_runtime, cp_worker;
            GRANT SELECT ON provisioning.cp_account_reservations TO flexcrm_archiver, flexcrm_replicator;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL ROLE cp_owner;
            SET LOCAL lock_timeout = '2s';
            DROP TABLE provisioning.cp_account_reservations;
            SQL);
    }
};
