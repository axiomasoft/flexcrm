<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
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
            CREATE SCHEMA IF NOT EXISTS billing AUTHORIZATION cp_owner;
            GRANT USAGE ON SCHEMA billing TO cp_runtime;
            CREATE TABLE billing.cp_checkout_orders (
                id uuid PRIMARY KEY,
                owner_identity_id uuid NOT NULL,
                request_key varchar(128) NOT NULL,
                input_hash char(64) NOT NULL,
                quote jsonb NOT NULL,
                expires_at timestamptz NOT NULL,
                operation_id uuid UNIQUE,
                accepted_at timestamptz,
                UNIQUE (owner_identity_id, request_key),
                CHECK ((accepted_at IS NULL) = (operation_id IS NULL)),
                CHECK (accepted_at IS NULL OR accepted_at < expires_at)
            );
            CREATE INDEX cp_checkout_owner_recent ON billing.cp_checkout_orders (owner_identity_id, id DESC);
            SQL);
        (new RlsPolicyBuilder($db, 'billing'))->forTable('cp_checkout_orders')
            ->forRuntimeRoles(['cp_runtime'])
            ->withDenyGuardGuc('flexcrm.actor_id')
            ->accountScoped('owner_identity_id', 'flexcrm.actor_id')
            ->allowDelete(false)
            ->applyToTable();
        $db->unprepared(<<<'SQL'
            REVOKE UPDATE ON billing.cp_checkout_orders FROM cp_runtime;
            GRANT UPDATE (operation_id, accepted_at) ON billing.cp_checkout_orders TO cp_runtime;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        $db = DB::connection($this->getConnection());
        MigrationSession::enter($db);
        $db->unprepared('DROP TABLE billing.cp_checkout_orders; RESET ROLE;');
    }
};
