<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE comms.webhook_subscriptions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                target_url text NOT NULL CHECK (target_url ~ '^https://' AND length(target_url) <= 2048),
                event_types text[] NOT NULL CHECK (cardinality(event_types) BETWEEN 1 AND 30),
                active_role_id uuid,
                signing_secret_encrypted bytea NOT NULL,
                previous_secret_encrypted bytea,
                previous_secret_expires_at timestamptz,
                is_active boolean NOT NULL DEFAULT true,
                consecutive_failures int NOT NULL DEFAULT 0 CHECK (consecutive_failures >= 0),
                circuit_open_until timestamptz,
                revision bigint NOT NULL DEFAULT 1,
                deleted_at timestamptz,
                command_receipts jsonb NOT NULL DEFAULT '{}',
                create_key varchar(96) NOT NULL,
                UNIQUE (company_id, id),
                UNIQUE (company_id, create_key),
                CHECK ((previous_secret_encrypted IS NULL) = (previous_secret_expires_at IS NULL))
            );
            CREATE TABLE comms.webhook_deliveries (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                subscription_id uuid NOT NULL,
                outbox_event_id uuid NOT NULL,
                event_type text NOT NULL,
                destination_url text NOT NULL,
                projection_role_id uuid,
                traceparent text NOT NULL,
                raw_body text NOT NULL,
                payload_jcs_sha256 varchar(96) NOT NULL CHECK (payload_jcs_sha256 ~ '^[0-9a-f]{64}$'),
                attempt_count int NOT NULL DEFAULT 0 CHECK (attempt_count BETWEEN 0 AND 10),
                status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'delivering', 'succeeded', 'retrying', 'dead_lettered')),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                attempt_window_start timestamptz NOT NULL DEFAULT clock_timestamp(),
                next_retry_at timestamptz DEFAULT clock_timestamp(),
                last_http_status int,
                last_error_code text,
                dead_lettered_at timestamptz,
                attempt_token uuid,
                lease_until timestamptz,
                revision bigint NOT NULL DEFAULT 1,
                command_receipts jsonb NOT NULL DEFAULT '{}',
                UNIQUE (company_id, id),
                UNIQUE (subscription_id, outbox_event_id),
                FOREIGN KEY (company_id, subscription_id) REFERENCES comms.webhook_subscriptions (company_id, id),
                CHECK ((attempt_token IS NULL) = (lease_until IS NULL))
            );
            CREATE INDEX ON comms.webhook_deliveries (company_id, next_retry_at, id) WHERE status IN ('pending', 'retrying');
            CREATE TABLE comms.webhook_dlq (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                delivery_id uuid NOT NULL,
                delivery_revision bigint NOT NULL,
                subscription_id uuid NOT NULL,
                outbox_event_id uuid NOT NULL,
                payload_jcs_sha256 varchar(96) NOT NULL,
                attempt_count int NOT NULL,
                status text NOT NULL DEFAULT 'dead_lettered' CHECK (status = 'dead_lettered'),
                next_retry_at timestamptz,
                last_http_status int,
                last_error_code text,
                dead_lettered_at timestamptz NOT NULL,
                UNIQUE (delivery_id, delivery_revision),
                FOREIGN KEY (company_id, delivery_id) REFERENCES comms.webhook_deliveries (company_id, id),
                FOREIGN KEY (company_id, subscription_id) REFERENCES comms.webhook_subscriptions (company_id, id)
            );
            SQL);
        $scope = "account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid)
            AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)
            AND (company_id = ANY ((SELECT NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[])::uuid[])
                OR ((SELECT current_setting('flexcrm.company_mode', true)) = 'system' AND current_user = 'comms_social_worker'))";
        $roles = 'comms_social_runtime, comms_social_worker';
        foreach (['webhook_subscriptions', 'webhook_deliveries', 'webhook_dlq'] as $table) {
            DB::unprepared("ALTER TABLE comms.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE comms.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON comms.{$table} FROM PUBLIC, {$roles};
                GRANT SELECT, INSERT ON comms.{$table} TO {$roles};
                CREATE POLICY webhook_select ON comms.{$table} FOR SELECT TO {$roles} USING ({$scope});
                CREATE POLICY webhook_insert ON comms.{$table} FOR INSERT TO {$roles} WITH CHECK ({$scope});");
        }
        DB::unprepared("GRANT UPDATE (target_url, event_types, active_role_id, signing_secret_encrypted,
                previous_secret_encrypted, previous_secret_expires_at, is_active, consecutive_failures,
                circuit_open_until, revision, deleted_at, command_receipts) ON comms.webhook_subscriptions TO {$roles};
            GRANT UPDATE (attempt_count, status, next_retry_at, last_http_status, last_error_code, dead_lettered_at,
                attempt_token, lease_until, revision, attempt_window_start, command_receipts) ON comms.webhook_deliveries TO {$roles};
            CREATE POLICY webhook_update ON comms.webhook_subscriptions FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY webhook_update ON comms.webhook_deliveries FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});");
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE comms.webhook_dlq, comms.webhook_deliveries, comms.webhook_subscriptions');
    }
};
