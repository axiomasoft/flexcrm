<?php

declare(strict_types=1);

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
            ALTER TABLE identity.cp_identities_invitations
                ADD COLUMN issuer_context jsonb,
                ADD COLUMN acceptance_profile jsonb;
            RESET ROLE;
        SQL);
    }

    public function down(): void
    {
        // A binary rollback must preserve in-flight acceptances.
        throw new LogicException('Roll back the application with the invitation columns retained.');
    }
};
