<?php

declare(strict_types=1);

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\NotificationDispatchFunction;
use Illuminate\Database\ConnectionInterface;

return new class extends FlexTenantMigration
{
    public function cell(): string
    {
        return 'messenger';
    }

    public function ddlPhase(): string
    {
        return 'expand';
    }

    protected function ownerRole(): string
    {
        return 'messenger_owner';
    }

    protected function targetSchema(): string
    {
        return 'notifications';
    }

    protected function allowedDatabasePattern(): string
    {
        return '/\A(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)\z/';
    }

    protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void
    {
        $db->unprepared(<<<'SQL'
            ALTER TABLE notifications.preferences ADD COLUMN channel_modes jsonb NOT NULL DEFAULT '{}'::jsonb
                CHECK (jsonb_typeof(channel_modes) = 'object');
            GRANT UPDATE (channel_modes) ON notifications.preferences TO messenger_runtime;
            GRANT UPDATE (expires_at) ON notifications.realtime_delivery_intents TO messenger_worker;
            ALTER TABLE notifications.realtime_delivery_intents DROP CONSTRAINT ntf_realtime_delivery_intents_state_check;
            ALTER TABLE notifications.realtime_delivery_intents ADD CONSTRAINT ntf_realtime_delivery_intents_state_check
                CHECK (state IN ('pending','submitting','completed','uncertain','expired_stale','dead_letter','revoked'));
            SQL);
        $account = RlsPolicyBuilder::gucUuidExpr('flexcrm.account_id');
        $actor = RlsPolicyBuilder::gucUuidExpr('flexcrm.actor_id');
        $company = RlsPolicyBuilder::gucUuidExpr('flexcrm.company_id');
        $own = "account_id = $account AND user_id = $actor";
        $runtime = "$own AND company_id = $company";
        $worker = "account_id = $account AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
        $db->unprepared(<<<SQL
            ALTER POLICY ntf_preferences_update ON notifications.preferences WITH CHECK ($own);
            REVOKE UPDATE (company_id) ON notifications.preferences, notifications.ntf_preferences FROM messenger_runtime;
            CREATE TABLE notifications.ntf_preference_commands (
                account_id uuid NOT NULL, user_id uuid NOT NULL, company_id uuid NOT NULL, role_id uuid NOT NULL,
                request_key uuid NOT NULL, input_hash text NOT NULL CHECK (input_hash ~ '^[0-9a-f]{64}$'),
                response_items jsonb NOT NULL CHECK (jsonb_typeof(response_items) = 'array'),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_id, user_id, request_key)
            );
            CREATE TABLE notifications.ntf_recipient_authorities (
                account_id uuid NOT NULL, user_id uuid NOT NULL, company_id uuid NOT NULL, session_id uuid NOT NULL,
                proof_ref jsonb NOT NULL CHECK (jsonb_typeof(proof_ref) = 'object'),
                observed_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (account_id, company_id, user_id, session_id)
            );
            CREATE TABLE notifications.ntf_email_intents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), account_id uuid NOT NULL,
                company_id uuid NOT NULL, user_id uuid NOT NULL, notice_id uuid NOT NULL, source_id uuid NOT NULL,
                window_key text NOT NULL, operation_id uuid, retry_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                state text NOT NULL DEFAULT 'leased'
                    CHECK (state IN ('leased', 'deferred', 'suppressed_empty', 'transferred', 'delivered', 'uncertain')),
                lease_token uuid, lease_expires_at timestamptz, updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                CHECK ((state = 'leased') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
                CHECK (operation_id IS NOT NULL OR state IN ('leased', 'deferred', 'suppressed_empty')),
                UNIQUE (account_id, company_id, user_id, notice_id, source_id)
            );
            CREATE FUNCTION notifications.reject_frozen_digest_rebinding() RETURNS trigger
            LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.operation_id IS NOT NULL THEN
                        RAISE EXCEPTION 'A digest operation must be reserved before freezing' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.operation_id IS NOT NULL AND
                    ROW(NEW.operation_id, NEW.window_key) IS DISTINCT FROM ROW(OLD.operation_id, OLD.window_key) THEN
                    RAISE EXCEPTION 'Frozen digest operation and window are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION notifications.reject_frozen_digest_rebinding() FROM PUBLIC;
            CREATE TRIGGER ntf_email_frozen_binding BEFORE INSERT OR UPDATE OF operation_id, window_key
                ON notifications.ntf_email_intents FOR EACH ROW EXECUTE FUNCTION notifications.reject_frozen_digest_rebinding();
            CREATE INDEX ntf_email_operation_idx ON notifications.ntf_email_intents (account_id, operation_id);
            CREATE INDEX ntf_email_retry_idx ON notifications.ntf_email_intents (account_id, retry_at, id) WHERE state = 'uncertain';
            CREATE TABLE notifications.ntf_digest_scan_cursor (
                account_id uuid PRIMARY KEY, last_notice_id uuid, updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
            );
            CREATE TABLE notifications.ntf_test_intents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), account_id uuid NOT NULL,
                company_id uuid NOT NULL, user_id uuid NOT NULL, role_id uuid NOT NULL, request_key uuid NOT NULL,
                input_hash text NOT NULL CHECK (input_hash ~ '^[0-9a-f]{64}$'), channel text NOT NULL,
                state text NOT NULL CHECK (state IN ('queued', 'delivered', 'uncertain')),
                lease_token uuid, lease_expires_at timestamptz,
                CHECK ((lease_token IS NULL) = (lease_expires_at IS NULL)),
                CHECK (state <> 'delivered' OR lease_token IS NULL),
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (account_id, company_id, user_id, request_key)
            );
            SQL);
        foreach (['ntf_preference_commands', 'ntf_recipient_authorities', 'ntf_email_intents', 'ntf_digest_scan_cursor', 'ntf_test_intents'] as $table) {
            $db->unprepared("ALTER TABLE notifications.$table ENABLE ROW LEVEL SECURITY;
                ALTER TABLE notifications.$table FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON notifications.$table FROM PUBLIC, messenger_runtime, messenger_worker;
                GRANT SELECT ON notifications.$table TO flexcrm_archiver, flexcrm_replicator;");
        }
        $db->unprepared(<<<SQL
            GRANT SELECT, INSERT ON notifications.ntf_preference_commands TO messenger_runtime;
            CREATE POLICY ntf_commands_read ON notifications.ntf_preference_commands FOR SELECT TO messenger_runtime USING ($own);
            CREATE POLICY ntf_commands_write ON notifications.ntf_preference_commands FOR INSERT TO messenger_runtime WITH CHECK ($runtime);
            GRANT SELECT, INSERT, UPDATE (proof_ref, observed_at) ON notifications.ntf_recipient_authorities TO messenger_runtime;
            GRANT SELECT ON notifications.ntf_recipient_authorities TO messenger_worker;
            CREATE POLICY ntf_authority_read ON notifications.ntf_recipient_authorities FOR SELECT TO messenger_runtime USING ($runtime);
            CREATE POLICY ntf_authority_insert ON notifications.ntf_recipient_authorities FOR INSERT TO messenger_runtime WITH CHECK ($runtime);
            CREATE POLICY ntf_authority_update ON notifications.ntf_recipient_authorities FOR UPDATE TO messenger_runtime USING ($runtime) WITH CHECK ($runtime);
            CREATE POLICY ntf_authority_worker ON notifications.ntf_recipient_authorities FOR SELECT TO messenger_worker USING ($worker);
            GRANT SELECT, INSERT, UPDATE (state, lease_token, lease_expires_at, operation_id, window_key, retry_at, updated_at) ON notifications.ntf_email_intents TO messenger_worker;
            CREATE POLICY ntf_email_read ON notifications.ntf_email_intents FOR SELECT TO messenger_worker USING ($worker);
            CREATE POLICY ntf_email_insert ON notifications.ntf_email_intents FOR INSERT TO messenger_worker WITH CHECK ($worker);
            CREATE POLICY ntf_email_update ON notifications.ntf_email_intents FOR UPDATE TO messenger_worker USING ($worker) WITH CHECK ($worker);
            GRANT SELECT, INSERT, UPDATE (last_notice_id, updated_at) ON notifications.ntf_digest_scan_cursor TO messenger_worker;
            CREATE POLICY ntf_digest_cursor_read ON notifications.ntf_digest_scan_cursor FOR SELECT TO messenger_worker USING ($worker);
            CREATE POLICY ntf_digest_cursor_insert ON notifications.ntf_digest_scan_cursor FOR INSERT TO messenger_worker WITH CHECK ($worker);
            CREATE POLICY ntf_digest_cursor_update ON notifications.ntf_digest_scan_cursor FOR UPDATE TO messenger_worker USING ($worker) WITH CHECK ($worker);
            GRANT SELECT, INSERT, UPDATE (state, lease_token, lease_expires_at) ON notifications.ntf_test_intents TO messenger_runtime;
            CREATE POLICY ntf_test_read ON notifications.ntf_test_intents FOR SELECT TO messenger_runtime USING ($runtime);
            CREATE POLICY ntf_test_insert ON notifications.ntf_test_intents FOR INSERT TO messenger_runtime WITH CHECK ($runtime);
            CREATE POLICY ntf_test_update ON notifications.ntf_test_intents FOR UPDATE TO messenger_runtime USING ($runtime) WITH CHECK ($runtime);
            SQL);
        (new NotificationDispatchFunction())->install(expanded: true);
    }

    protected function downTenant(ConnectionInterface $db): void
    {
        // Application rollback retains channel preferences and the N−1 compatibility view.
        throw new LogicException('Notification channel expansion requires a separate contract migration.');
    }
};
