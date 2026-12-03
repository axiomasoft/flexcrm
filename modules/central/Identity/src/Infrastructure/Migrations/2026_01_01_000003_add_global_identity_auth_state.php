<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Wire\Server\WireCommandStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

$commandsSchema = (new WireCommandStore('identity', 'cp_identities_wire_commands', true))->schemaSql('flexcrm.account_id');

return new class($commandsSchema) extends Migration
{
    protected $connection = 'control_plane';

    public function __construct(private readonly string $commandsSchema) {}

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $db->unprepared(<<<'SQL'
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            SET LOCAL lock_timeout = '2s';

            ALTER TABLE identity.cp_identities
                ADD COLUMN timezone text NOT NULL DEFAULT 'UTC',
                ADD COLUMN mfa_secret text,
                ADD COLUMN mfa_recovery_hashes jsonb NOT NULL DEFAULT '[]',
                ADD COLUMN mfa_last_step bigint,
                ADD COLUMN password_changed_at timestamptz,
                ADD COLUMN identity_event_sequence bigint NOT NULL DEFAULT 0;
            ALTER TABLE identity.cp_refresh_tokens ADD COLUMN reuse_detected_at timestamptz;
            CREATE INDEX cp_refresh_tokens_reused_family
                ON identity.cp_refresh_tokens (token_family_id) WHERE reuse_detected_at IS NOT NULL;
            ALTER TABLE identity.cp_revocation_epochs ADD COLUMN pat_epoch bigint NOT NULL DEFAULT 0 CHECK (pat_epoch >= 0);

            CREATE TABLE identity.cp_identities_pat (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                tokenable_id uuid NOT NULL REFERENCES identity.cp_identities(id) ON DELETE CASCADE,
                tokenable_type text NOT NULL,
                name text NOT NULL,
                token char(64) NOT NULL UNIQUE CHECK (token ~ '^[0-9a-f]{64}$'),
                abilities jsonb NOT NULL CHECK (jsonb_typeof(abilities) = 'array' AND jsonb_array_length(abilities) > 0),
                principal_type text NOT NULL DEFAULT 'api_key' CHECK (principal_type = 'api_key'),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                active_role_id uuid NOT NULL,
                issued_account_epoch bigint NOT NULL CHECK (issued_account_epoch >= 1),
                expires_at timestamptz NOT NULL,
                revoked_at timestamptz,
                last_used_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (expires_at > created_at AND expires_at <= created_at + interval '2160 hours')
            );
            CREATE INDEX cp_identities_pat_subject ON identity.cp_identities_pat (tokenable_id, account_id);

            CREATE TABLE identity.cp_identities_invitations (
                id uuid PRIMARY KEY,
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                role_id uuid NOT NULL,
                invited_by uuid NOT NULL REFERENCES identity.cp_identities(id),
                delivery_email text NOT NULL,
                expires_at timestamptz NOT NULL,
                accepting_identity uuid REFERENCES identity.cp_identities(id),
                acceptance_key char(64),
                accepting_account_epoch bigint CHECK (accepting_account_epoch >= 1),
                accepted_at timestamptz
            );

            CREATE TABLE identity.cp_identities_password_resets (
                id uuid PRIMARY KEY,
                request_ciphertext text NOT NULL,
                token_digest char(64) NOT NULL,
                identity_id uuid REFERENCES identity.cp_identities(id) ON DELETE CASCADE,
                issued_global_epoch bigint CHECK (issued_global_epoch >= 1),
                expires_at timestamptz NOT NULL,
                lease_id uuid,
                lease_until timestamptz,
                sent_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX cp_identities_password_resets_unsent
                ON identity.cp_identities_password_resets (created_at) WHERE sent_at IS NULL;
            CREATE INDEX cp_identities_password_resets_subject
                ON identity.cp_identities_password_resets (identity_id);

            CREATE TABLE identity.cp_identities_rest_commands (
                identity_id uuid NOT NULL REFERENCES identity.cp_identities(id) ON DELETE CASCADE,
                operation text NOT NULL,
                idempotency_key varchar(128) NOT NULL,
                input_digest char(64) NOT NULL,
                result_ciphertext text NOT NULL,
                PRIMARY KEY (identity_id, operation, idempotency_key)
            );

            REVOKE ALL ON identity.cp_identities_pat, identity.cp_identities_invitations,
                identity.cp_identities_password_resets, identity.cp_identities_rest_commands FROM PUBLIC;
            GRANT SELECT, INSERT ON identity.cp_identities_pat TO cp_runtime;
            GRANT UPDATE (revoked_at, last_used_at, updated_at) ON identity.cp_identities_pat TO cp_runtime;
            GRANT SELECT, INSERT, UPDATE ON identity.cp_identities_invitations TO cp_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE ON identity.cp_identities_password_resets TO cp_runtime, cp_worker;
            GRANT SELECT, INSERT ON identity.cp_identities_rest_commands TO cp_runtime;
        SQL);
        $db->unprepared($this->commandsSchema);
        $db->unprepared(<<<'SQL'
            REVOKE ALL ON identity.cp_identities_wire_commands FROM PUBLIC;
            GRANT SELECT, INSERT, UPDATE ON identity.cp_identities_wire_commands TO cp_runtime;
            RESET ROLE;
        SQL);
    }

    public function down(): void
    {
        MigrationDownGuard::assertAllowed($this->getConnection());
        DB::connection($this->getConnection())->unprepared(<<<'SQL'
            SET LOCAL ROLE cp_owner;
            SET LOCAL search_path = pg_catalog, pg_temp;
            DROP TABLE identity.cp_identities_wire_commands, identity.cp_identities_rest_commands,
                identity.cp_identities_password_resets, identity.cp_identities_invitations, identity.cp_identities_pat;
            ALTER TABLE identity.cp_revocation_epochs DROP COLUMN pat_epoch;
            ALTER TABLE identity.cp_refresh_tokens DROP COLUMN reuse_detected_at;
            ALTER TABLE identity.cp_identities DROP COLUMN timezone, DROP COLUMN mfa_secret,
                DROP COLUMN mfa_recovery_hashes, DROP COLUMN mfa_last_step, DROP COLUMN password_changed_at, DROP COLUMN identity_event_sequence;
            RESET ROLE;
        SQL);
    }
};
