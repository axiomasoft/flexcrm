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
            CREATE TABLE cp_signing_keys (
                key_id text PRIMARY KEY CHECK (key_id ~ '^flexcrm:ed25519:[0-9]{4}-[0-9]{2}:[a-z0-9_-]+$'),
                purpose text NOT NULL CHECK (purpose IN ('entitlement_snapshot', 'billable_feed')),
                public_key_hex char(64) NOT NULL CHECK (public_key_hex ~ '^[0-9a-f]{64}$'),
                secret_ref text NOT NULL CHECK (secret_ref LIKE 'secret://%'),
                status text NOT NULL CHECK (status IN ('active', 'verify_only', 'revoked')),
                activated_at timestamptz NOT NULL,
                retired_at timestamptz CHECK (retired_at >= activated_at),
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX cp_signing_keys_active_purpose ON cp_signing_keys (purpose) WHERE status = 'active';

            CREATE TABLE cp_entitlement_epoch_heads (
                space_id uuid NOT NULL,
                account_id uuid NOT NULL,
                policy_epoch bigint NOT NULL DEFAULT 0 CHECK (policy_epoch >= 0),
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (space_id, account_id)
            );

            CREATE TABLE cp_entitlement_snapshots (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                space_id uuid NOT NULL,
                account_id uuid NOT NULL,
                policy_epoch bigint NOT NULL CHECK (policy_epoch > 0),
                schema_version text NOT NULL DEFAULT 'entitlement.snapshot.v1',
                payload_jcs text NOT NULL,
                payload_sha256 char(64) NOT NULL CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
                key_id text NOT NULL REFERENCES cp_signing_keys (key_id),
                ed25519_sig char(128) NOT NULL CHECK (ed25519_sig ~ '^[0-9a-f]{128}$'),
                issued_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                stale_until timestamptz NOT NULL,
                CHECK (expires_at > issued_at AND stale_until >= expires_at),
                UNIQUE (space_id, account_id, policy_epoch)
            );
            CREATE INDEX cp_entitlement_snapshots_account_epoch ON cp_entitlement_snapshots (account_id, policy_epoch DESC);

            -- Bind the native writer to the FlexCRM account and UUID refund command.
            CREATE TABLE trf_grant_freezes (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                space_id uuid NOT NULL REFERENCES trf_spaces (id),
                account_id uuid NOT NULL,
                grant_id uuid NOT NULL,
                refund_command_id uuid NOT NULL,
                pool_id uuid NOT NULL,
                effective_grant_id uuid NOT NULL,
                operation_key text NOT NULL CHECK (operation_key <> ''),
                amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0 AND amount_minor < 'Infinity'::numeric),
                frozen_minor numeric(38,0) GENERATED ALWAYS AS (amount_minor) STORED CHECK (frozen_minor > 0),
                state text NOT NULL CHECK (state IN ('frozen', 'committed', 'released')),
                status text GENERATED ALWAYS AS (state) STORED CHECK (status IN ('frozen', 'committed', 'released')),
                reissued_grant_id uuid,
                reason text NOT NULL CHECK (reason <> ''),
                evidence_ref jsonb NOT NULL,
                source_ref jsonb NOT NULL,
                source_key text GENERATED ALWAYS AS (trf_ref_key(source_ref)) STORED NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                resolved_at timestamptz,
                UNIQUE (space_id, id),
                UNIQUE (space_id, refund_command_id),
                UNIQUE (space_id, source_key, operation_key),
                FOREIGN KEY (space_id, grant_id) REFERENCES trf_grants (space_id, id),
                FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES trf_grants (space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id, effective_grant_id) REFERENCES trf_grants (space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id, reissued_grant_id) REFERENCES trf_grants (space_id, pool_id, id),
                CHECK (operation_key = refund_command_id::text),
                CHECK ((state = 'frozen' AND resolved_at IS NULL AND reissued_grant_id IS NULL)
                    OR (state IN ('committed', 'released') AND resolved_at IS NOT NULL))
            );
            CREATE INDEX trf_grant_freezes_active ON trf_grant_freezes (space_id, grant_id) WHERE status = 'frozen';
            CREATE INDEX trf_grant_freezes_grant ON trf_grant_freezes (space_id, effective_grant_id, state, id);

            CREATE FUNCTION trf_bind_refund_freeze() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
            DECLARE
                beneficiary jsonb;
                account uuid;
                command uuid;
            BEGIN
                SELECT g.beneficiary_ref INTO beneficiary FROM trf_grants AS g
                WHERE g.space_id = NEW.space_id AND g.pool_id = NEW.pool_id AND g.id = NEW.grant_id;
                IF beneficiary ->> 'namespace' IS DISTINCT FROM 'flexcrm'
                    OR beneficiary ->> 'type' IS DISTINCT FROM 'account'
                    OR pg_input_is_valid(beneficiary ->> 'external_id', 'uuid') IS DISTINCT FROM true
                    OR NOT pg_input_is_valid(NEW.operation_key, 'uuid') THEN
                    RAISE EXCEPTION 'A freeze requires an account grant and a UUID refund command' USING ERRCODE = '23514';
                END IF;

                account := (beneficiary ->> 'external_id')::uuid;
                command := NEW.operation_key::uuid;
                IF (NEW.account_id IS NOT NULL AND NEW.account_id <> account)
                    OR (NEW.refund_command_id IS NOT NULL AND NEW.refund_command_id <> command) THEN
                    RAISE EXCEPTION 'Refund freeze binding mismatch' USING ERRCODE = '23514';
                END IF;
                NEW.account_id := account;
                NEW.refund_command_id := command;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION trf_bind_refund_freeze() FROM PUBLIC;
            CREATE TRIGGER trf_bind_refund_freeze BEFORE INSERT ON trf_grant_freezes
                FOR EACH ROW EXECUTE FUNCTION trf_bind_refund_freeze();

            CREATE TABLE cp_vertical_catalog (
                slot_key text PRIMARY KEY CHECK (slot_key ~ '^app:[a-z0-9_]+$'),
                module_slug text NOT NULL UNIQUE,
                default_enabled boolean NOT NULL DEFAULT false,
                tariff_feature_key text NOT NULL,
                meta_json jsonb,
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE cp_entitlement_outbox (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                policy_epoch bigint NOT NULL CHECK (policy_epoch > 0),
                severity text NOT NULL CHECK (severity IN ('normal', 'kill_switch')),
                payload_json jsonb NOT NULL,
                published_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX cp_entitlement_outbox_pending
                ON cp_entitlement_outbox (severity, created_at) WHERE published_at IS NULL;

            REVOKE ALL ON cp_signing_keys, cp_entitlement_epoch_heads, cp_entitlement_snapshots, trf_grant_freezes,
                cp_vertical_catalog, cp_entitlement_outbox FROM PUBLIC;
            GRANT SELECT ON cp_entitlement_epoch_heads, cp_entitlement_snapshots, cp_vertical_catalog TO cp_runtime;
            GRANT SELECT (key_id, purpose, public_key_hex, status, activated_at, retired_at) ON cp_signing_keys TO cp_runtime;
            GRANT SELECT ON cp_signing_keys, cp_entitlement_epoch_heads, cp_entitlement_snapshots, trf_grant_freezes,
                cp_vertical_catalog, cp_entitlement_outbox TO cp_worker;
            GRANT INSERT, UPDATE ON cp_entitlement_epoch_heads, cp_vertical_catalog TO cp_worker;
            GRANT INSERT ON trf_grant_freezes TO cp_worker;
            GRANT UPDATE (effective_grant_id, reissued_grant_id, state, resolved_at) ON trf_grant_freezes TO cp_worker;
            GRANT INSERT ON cp_entitlement_snapshots, cp_entitlement_outbox TO cp_worker;
            GRANT UPDATE (published_at) ON cp_entitlement_outbox TO cp_worker;
            GRANT SELECT, INSERT, UPDATE ON cp_signing_keys TO cp_maintenance;
            RESET ROLE;
            SQL);
    }

    public function down(): void
    {
        $connection = $this->getConnection();
        MigrationDownGuard::assertAllowed($connection);
        $db = DB::connection($connection);
        MigrationSession::enter($db);
        $db->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS entitlements.cp_entitlement_outbox, entitlements.cp_vertical_catalog, entitlements.trf_grant_freezes,
                entitlements.cp_entitlement_snapshots, entitlements.cp_entitlement_epoch_heads, entitlements.cp_signing_keys;
            DROP FUNCTION IF EXISTS entitlements.trf_bind_refund_freeze();
            RESET ROLE;
            SQL);
    }
};
