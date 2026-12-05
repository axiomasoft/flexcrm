<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class NotificationSchema
{
    public function install(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS notifications;

            CREATE TABLE notifications.ntf_group_members_ref (
                account_id uuid NOT NULL,
                company_id uuid NOT NULL,
                group_id uuid NOT NULL,
                user_id uuid NOT NULL,
                state text NOT NULL CHECK (state IN ('active', 'left')),
                revision bigint NOT NULL DEFAULT 1 CHECK (revision >= 1),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (company_id, group_id, user_id)
            );
            CREATE INDEX ntf_group_members_ref_user ON notifications.ntf_group_members_ref (company_id, user_id, group_id)
                WHERE state = 'active';

            CREATE TABLE notifications.ntf_notifications (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid,
                source_event_id uuid NOT NULL,
                latest_source_event_id uuid NOT NULL,
                coalesced_source_event_ids uuid[] NOT NULL DEFAULT ARRAY[]::uuid[],
                recipient_id uuid NOT NULL,
                category text NOT NULL,
                urgency text NOT NULL CHECK (urgency IN ('mandatory_immediate','direct_action','ambient_digest')),
                is_mandatory_immediate boolean NOT NULL DEFAULT false,
                coalescing_key text,
                item_count integer NOT NULL DEFAULT 1 CHECK (item_count >= 1),
                payload_json jsonb NOT NULL CHECK (pg_catalog.octet_length(payload_json::text) <= 8192),
                read_at timestamptz,
                emailed_at timestamptz,
                digest_due_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                UNIQUE (source_event_id, recipient_id),
                CHECK (is_mandatory_immediate = (urgency = 'mandatory_immediate')),
                CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL)
            ) WITH (fillfactor=80, autovacuum_vacuum_scale_factor=0.02);
            CREATE UNIQUE INDEX ntf_unread_coalescing ON notifications.ntf_notifications (recipient_id, coalescing_key)
                WHERE read_at IS NULL AND coalescing_key IS NOT NULL;
            CREATE INDEX ntf_notifications_company ON notifications.ntf_notifications (company_id, recipient_id, created_at DESC);
            CREATE INDEX ntf_inbox ON notifications.ntf_notifications (recipient_id, created_at DESC, id DESC);
            CREATE INDEX ntf_coalesced_sources ON notifications.ntf_notifications USING gin (coalesced_source_event_ids);
            CREATE INDEX ntf_due_digest ON notifications.ntf_notifications (digest_due_at, recipient_id)
                WHERE read_at IS NULL AND emailed_at IS NULL AND NOT is_mandatory_immediate;

            CREATE TABLE notifications.ntf_preferences (
                account_id uuid NOT NULL,
                user_id uuid NOT NULL,
                company_id uuid,
                category text NOT NULL,
                digest_mode text NOT NULL DEFAULT 'instant' CHECK (digest_mode IN ('instant','hourly','daily','off')),
                channels_json jsonb NOT NULL DEFAULT '{}',
                quiet_hours_json jsonb,
                updated_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                PRIMARY KEY (user_id, category),
                CHECK (category NOT IN ('requires_ack', 'security', 'role_revoke', 'hitl')
                    OR (digest_mode = 'instant' AND quiet_hours_json IS NULL))
            );
            CREATE INDEX ntf_preferences_company ON notifications.ntf_preferences (company_id, user_id);

            CREATE TABLE notifications.ntf_realtime_delivery_intents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid,
                source_event_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                delivery_mode text NOT NULL CHECK (delivery_mode IN ('user_private','channel_broadcast')),
                event_name text NOT NULL DEFAULT 'ntf.created',
                payload_json jsonb NOT NULL CHECK (pg_catalog.octet_length(payload_json::text) <= 8192),
                is_mandatory_immediate boolean NOT NULL DEFAULT false,
                state text NOT NULL DEFAULT 'pending'
                    CHECK (state IN ('pending','submitting','completed','uncertain','expired_stale','dead_letter')),
                attempts smallint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                lease_token uuid,
                lease_expires_at timestamptz,
                available_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                expires_at timestamptz NOT NULL DEFAULT (pg_catalog.clock_timestamp() + interval '5 minutes'),
                CHECK ((state = 'submitting' AND lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)
                    OR (state <> 'submitting' AND lease_token IS NULL AND lease_expires_at IS NULL)),
                CHECK (delivery_mode <> 'channel_broadcast' OR company_id IS NOT NULL),
                UNIQUE (source_event_id, recipient_id)
            ) WITH (fillfactor=75);
            CREATE INDEX ntf_intent_company ON notifications.ntf_realtime_delivery_intents (company_id, id);
            CREATE INDEX ntf_intent_pending ON notifications.ntf_realtime_delivery_intents (available_at, id) WHERE state = 'pending';
            CREATE INDEX ntf_intent_submitting ON notifications.ntf_realtime_delivery_intents (lease_expires_at, id) WHERE state = 'submitting';
            CREATE INDEX ntf_intent_uncertain ON notifications.ntf_realtime_delivery_intents (available_at, id) WHERE state = 'uncertain';
            SQL);
        RealtimeIntentSchema::protect('notifications.ntf_realtime_delivery_intents', 'state');
        $this->installPolicies();
        (new NotificationDispatchFunction())->install();
        (new RealtimeAudienceFunction())->install();
    }

    public function uninstall(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION audit.can_subscribe_realtime_scope_v1(text, uuid);
            DROP FUNCTION notifications.dispatch_notification_batch_v1(uuid, jsonb, boolean);
            DROP FUNCTION notifications.dispatch_notification_v1(uuid, uuid, uuid, text, text, text, jsonb, boolean);
            REVOKE USAGE ON SCHEMA audit FROM org_tree_reader;
            REVOKE USAGE ON SCHEMA notifications FROM org_tree_reader;
            DROP TABLE notifications.ntf_group_members_ref;
            DROP TABLE notifications.ntf_realtime_delivery_intents, notifications.ntf_preferences, notifications.ntf_notifications;
            SQL);
    }

    private function installPolicies(): void
    {
        $account = RealtimeIntentSchema::ACCOUNT;
        $worker = RealtimeIntentSchema::WORKER;
        $producer = RealtimeIntentSchema::PRODUCER;
        $writer = "({$producer}) OR ({$worker})";
        $actor = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)";
        $company = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)";
        $visible = "(SELECT NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''))::uuid[]";
        $erasureJob = "(SELECT NULLIF(pg_catalog.current_setting('messenger.erasure_job', true), '')::uuid)";
        $recipient = "{$account} AND recipient_id = {$actor}";
        $preferenceOwner = "{$account} AND user_id = {$actor}";
        $preferences = "{$producer} AND user_id = {$actor}";
        $definer = 'messenger_migrator, messenger_owner';
        foreach (['ntf_notifications', 'ntf_preferences'] as $table) {
            DB::unprepared("ALTER TABLE notifications.{$table} ENABLE ROW LEVEL SECURITY;
                ALTER TABLE notifications.{$table} FORCE ROW LEVEL SECURITY;
                REVOKE ALL ON notifications.{$table} FROM PUBLIC, messenger_runtime, messenger_worker;");
        }
        DB::unprepared("GRANT SELECT, UPDATE (read_at) ON notifications.ntf_notifications TO messenger_runtime;
            GRANT SELECT, UPDATE (emailed_at) ON notifications.ntf_notifications TO messenger_worker;
            GRANT SELECT, INSERT, UPDATE (latest_source_event_id, coalesced_source_event_ids, item_count, payload_json, updated_at, digest_due_at, emailed_at)
                ON notifications.ntf_notifications TO {$definer};
            CREATE POLICY ntf_inbox_read ON notifications.ntf_notifications FOR SELECT TO messenger_runtime USING ({$recipient});
            CREATE POLICY ntf_inbox_mark_read ON notifications.ntf_notifications FOR UPDATE TO messenger_runtime
                USING ({$recipient}) WITH CHECK ({$recipient});
            CREATE POLICY ntf_digest_read ON notifications.ntf_notifications FOR SELECT TO messenger_worker USING ({$worker});
            CREATE POLICY ntf_digest_settle ON notifications.ntf_notifications FOR UPDATE TO messenger_worker
                USING ({$worker}) WITH CHECK ({$worker});
            CREATE POLICY ntf_producer_read ON notifications.ntf_notifications FOR SELECT TO {$definer} USING ({$writer});
            CREATE POLICY ntf_producer_insert ON notifications.ntf_notifications FOR INSERT TO {$definer} WITH CHECK ({$writer});
            CREATE POLICY ntf_producer_coalesce ON notifications.ntf_notifications FOR UPDATE TO {$definer} USING ({$writer}) WITH CHECK ({$writer});
            CREATE POLICY ntf_inbox_deny_delete ON notifications.ntf_notifications FOR DELETE TO messenger_runtime, messenger_worker USING ({$account} AND false);
            CREATE POLICY ntf_notifications_system ON notifications.ntf_notifications FOR ALL TO messenger_maintenance, messenger_migrator USING ({$worker}) WITH CHECK ({$worker});
            GRANT SELECT, INSERT, UPDATE (company_id, digest_mode, quiet_hours_json, updated_at) ON notifications.ntf_preferences TO messenger_runtime;
            GRANT SELECT ON notifications.ntf_preferences TO {$definer}, messenger_worker;
            CREATE POLICY ntf_preferences_read ON notifications.ntf_preferences FOR SELECT TO messenger_runtime USING ({$preferenceOwner});
            CREATE POLICY ntf_preferences_insert ON notifications.ntf_preferences FOR INSERT TO messenger_runtime WITH CHECK ({$preferences});
            CREATE POLICY ntf_preferences_update ON notifications.ntf_preferences FOR UPDATE TO messenger_runtime USING ({$preferenceOwner}) WITH CHECK ({$preferences});
            CREATE POLICY ntf_preferences_producer_read ON notifications.ntf_preferences FOR SELECT TO {$definer} USING ({$account});
            CREATE POLICY ntf_preferences_digest_read ON notifications.ntf_preferences FOR SELECT TO messenger_worker USING ({$worker});
            CREATE POLICY ntf_preferences_deny_delete ON notifications.ntf_preferences FOR DELETE TO messenger_runtime, messenger_worker USING ({$account} AND false);
            CREATE POLICY ntf_preferences_system ON notifications.ntf_preferences FOR ALL TO messenger_maintenance, messenger_migrator USING ({$worker}) WITH CHECK ({$worker});
            GRANT INSERT ON notifications.ntf_realtime_delivery_intents TO {$definer};
            CREATE POLICY ntf_producer_intent ON notifications.ntf_realtime_delivery_intents FOR INSERT TO {$definer} WITH CHECK ({$writer});
            ALTER TABLE notifications.ntf_group_members_ref ENABLE ROW LEVEL SECURITY;
            ALTER TABLE notifications.ntf_group_members_ref FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON notifications.ntf_group_members_ref FROM PUBLIC, messenger_runtime, messenger_worker;
            GRANT USAGE ON SCHEMA notifications TO org_tree_reader, messenger_runtime, messenger_worker;
            GRANT SELECT ON notifications.ntf_group_members_ref TO org_tree_reader;
            GRANT SELECT, INSERT, UPDATE (state, revision, updated_at), DELETE ON notifications.ntf_group_members_ref TO messenger_worker;
            CREATE POLICY ntf_group_members_org_reader_select ON notifications.ntf_group_members_ref FOR SELECT TO org_tree_reader
                USING ({$account} AND company_id = ANY ({$visible}));
            CREATE POLICY ntf_group_members_worker_read ON notifications.ntf_group_members_ref FOR SELECT TO messenger_worker USING ({$worker});
            CREATE POLICY ntf_group_members_worker_insert ON notifications.ntf_group_members_ref FOR INSERT TO messenger_worker WITH CHECK ({$worker});
            CREATE POLICY ntf_group_members_worker_update ON notifications.ntf_group_members_ref FOR UPDATE TO messenger_worker USING ({$worker}) WITH CHECK ({$worker});
            CREATE POLICY ntf_group_members_erasure_delete ON notifications.ntf_group_members_ref FOR DELETE TO messenger_worker
                USING ({$worker} AND company_id = {$company} AND {$erasureJob} IS NOT NULL);
            CREATE POLICY ntf_group_members_deny_delete ON notifications.ntf_group_members_ref FOR DELETE TO messenger_runtime USING ({$account} AND false);
            CREATE POLICY ntf_group_members_system ON notifications.ntf_group_members_ref FOR ALL TO messenger_maintenance, messenger_migrator USING ({$worker}) WITH CHECK ({$worker});");
    }
}
