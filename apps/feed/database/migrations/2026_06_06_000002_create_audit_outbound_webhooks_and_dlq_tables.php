<?php

declare(strict_types=1);


use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'feed';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'feed_owner';
    }

    protected function targetSchema(): string
    {
        return 'audit';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE audit.webhook_subscriptions (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                target_url text NOT NULL CHECK (target_url ~ '^https://' AND length(target_url) <= 2048),
                event_types text[] NOT NULL CHECK (cardinality(event_types) BETWEEN 1 AND 30),
                active_role_id uuid,
                operator_id uuid,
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
            CREATE TABLE audit.webhook_deliveries (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                subscription_id uuid NOT NULL,
                outbox_event_id uuid NOT NULL,
                event_type text NOT NULL,
                destination_url text NOT NULL,
                projection_role_id uuid,
                operation_id uuid,
                attempt_headers jsonb,
                dispatch_after timestamptz NOT NULL DEFAULT '-infinity',
                traceparent text NOT NULL,
                raw_body text NOT NULL,
                payload_jcs_sha256 varchar(96) NOT NULL CHECK (payload_jcs_sha256 ~ '^[0-9a-f]{64}$'),
                attempt_count int NOT NULL DEFAULT 0 CHECK (attempt_count BETWEEN 0 AND 10),
                status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'delivering', 'succeeded', 'retrying', 'dead_lettered')),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                attempt_window_start timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                next_retry_at timestamptz DEFAULT pg_catalog.clock_timestamp(),
                last_http_status int,
                last_error_code text,
                dead_lettered_at timestamptz,
                attempt_token uuid,
                lease_until timestamptz,
                revision bigint NOT NULL DEFAULT 1,
                command_receipts jsonb NOT NULL DEFAULT '{}',
                UNIQUE (company_id, id),
                UNIQUE (subscription_id, outbox_event_id),
                FOREIGN KEY (company_id, subscription_id) REFERENCES audit.webhook_subscriptions (company_id, id),
                CHECK ((attempt_token IS NULL) = (lease_until IS NULL))
            );
            CREATE INDEX ON audit.webhook_deliveries (company_id, next_retry_at, id) WHERE status IN ('pending', 'retrying');
            CREATE INDEX webhook_expired ON audit.webhook_deliveries (account_id, lease_until, id) WHERE status = 'delivering';
            CREATE TABLE audit.webhook_dlq (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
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
                FOREIGN KEY (company_id, delivery_id) REFERENCES audit.webhook_deliveries (company_id, id),
                FOREIGN KEY (company_id, subscription_id) REFERENCES audit.webhook_subscriptions (company_id, id)
            );
            CREATE INDEX webhook_dlq_company_idx ON audit.webhook_dlq (company_id, dead_lettered_at DESC);
            SQL);

        $companyActive = "(SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), ''), NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))::uuid)";
        $scope = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
            AND company_id = {$companyActive}
            AND (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[])
                OR ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system' AND current_user = 'feed_worker'))";
        $deny = "false AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL";
        $roles = 'feed_runtime, feed_worker';

        foreach (['webhook_subscriptions', 'webhook_deliveries', 'webhook_dlq'] as $table) {
            $db->unprepared("ALTER TABLE audit.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE audit.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON audit.{$table} FROM PUBLIC, {$roles};
                GRANT SELECT, INSERT ON audit.{$table} TO {$roles};
                GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE audit.{$table} TO feed_maintenance;
                GRANT SELECT ON TABLE audit.{$table} TO flexcrm_archiver, flexcrm_replicator;
                CREATE POLICY webhook_select ON audit.{$table} AS PERMISSIVE FOR SELECT TO {$roles} USING ({$scope});
                CREATE POLICY webhook_insert ON audit.{$table} AS PERMISSIVE FOR INSERT TO {$roles} WITH CHECK ({$scope});
                CREATE POLICY webhook_maintenance ON audit.{$table} AS PERMISSIVE FOR ALL TO feed_maintenance USING (true) WITH CHECK (true);");
        }

        $db->unprepared(<<<SQL
            GRANT UPDATE (target_url, event_types, active_role_id, operator_id, signing_secret_encrypted,
                previous_secret_encrypted, previous_secret_expires_at, is_active, consecutive_failures,
                circuit_open_until, revision, deleted_at, command_receipts) ON audit.webhook_subscriptions TO {$roles};
            GRANT UPDATE (attempt_count, status, next_retry_at, last_http_status, last_error_code, dead_lettered_at,
                attempt_token, lease_until, revision, attempt_window_start, command_receipts) ON audit.webhook_deliveries TO {$roles};
            GRANT UPDATE (operation_id, attempt_headers, dispatch_after) ON audit.webhook_deliveries TO feed_worker;
            CREATE POLICY webhook_update ON audit.webhook_subscriptions AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY webhook_delete ON audit.webhook_subscriptions AS PERMISSIVE FOR DELETE TO {$roles} USING ({$scope});
            CREATE POLICY webhook_update ON audit.webhook_deliveries AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY webhook_delete ON audit.webhook_deliveries AS PERMISSIVE FOR DELETE TO {$roles} USING ({$deny});
            CREATE POLICY webhook_dlq_update ON audit.webhook_dlq AS PERMISSIVE FOR UPDATE TO {$roles} USING ({$scope}) WITH CHECK ({$scope});
            CREATE POLICY webhook_dlq_delete ON audit.webhook_dlq AS PERMISSIVE FOR DELETE TO {$roles} USING ({$scope});
            CREATE POLICY webhook_worker_scan ON audit.webhook_deliveries AS PERMISSIVE FOR SELECT TO feed_worker
                USING (account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
                    AND {$companyActive} IS NULL);
            CREATE POLICY webhook_worker_scan ON audit.webhook_subscriptions AS PERMISSIVE FOR SELECT TO feed_worker
                USING (account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                    AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'
                    AND {$companyActive} IS NULL);
            SQL);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        $db->unprepared('DROP TABLE IF EXISTS audit.webhook_dlq, audit.webhook_deliveries, audit.webhook_subscriptions');
    }
};
