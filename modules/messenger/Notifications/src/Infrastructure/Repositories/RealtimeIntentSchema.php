<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class RealtimeIntentSchema
{
    public const string ACCOUNT = "account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)";
    public const string WORKER = self::ACCOUNT." AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'";
    public const string PRODUCER = self::ACCOUNT." AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) IS NOT NULL
        AND ((company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
            OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all'))";

    public function install(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE messenger.msg_realtime_publish_intents (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                account_id uuid NOT NULL,
                company_id uuid,
                source_event_id uuid NOT NULL,
                recipient_id uuid NOT NULL,
                disposition text NOT NULL CHECK (disposition IN ('deliver','clear')),
                space text CHECK (space IN ('msg','ent','omni')),
                chatom_channel_id uuid,
                acl_version bigint CHECK (acl_version > 0),
                event_name text NOT NULL CHECK (event_name IN ('comms.message.posted','comms.channel.rotated','comms.session.revoked')),
                payload jsonb NOT NULL DEFAULT '{}' CHECK (pg_catalog.octet_length(payload::text) <= 8192),
                status text NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending','submitting','published','uncertain','expired_stale','dead_letter')),
                attempts smallint NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                lease_token uuid,
                lease_expires_at timestamptz,
                available_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                expires_at timestamptz NOT NULL DEFAULT (pg_catalog.clock_timestamp() + interval '5 minutes'),
                CHECK ((status = 'submitting' AND lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)
                    OR (status <> 'submitting' AND lease_token IS NULL AND lease_expires_at IS NULL)),
                CHECK ((disposition = 'clear' AND event_name = 'comms.session.revoked'
                    AND space IS NULL AND chatom_channel_id IS NULL AND acl_version IS NULL)
                    OR (disposition = 'deliver' AND event_name <> 'comms.session.revoked'
                    AND space IS NOT NULL AND chatom_channel_id IS NOT NULL AND acl_version IS NOT NULL)),
                UNIQUE (source_event_id, recipient_id, disposition)
            );
            CREATE INDEX msg_realtime_company ON messenger.msg_realtime_publish_intents (company_id, id);
            CREATE INDEX msg_realtime_pending ON messenger.msg_realtime_publish_intents (available_at, id) WHERE status = 'pending';
            CREATE INDEX msg_realtime_submitting ON messenger.msg_realtime_publish_intents (lease_expires_at, id) WHERE status = 'submitting';
            CREATE INDEX msg_realtime_uncertain ON messenger.msg_realtime_publish_intents (available_at, id) WHERE status = 'uncertain';
            SQL);
        self::protect('messenger.msg_realtime_publish_intents', 'status');
        // Earlier module policies require a human actor for reads. The worker only needs channel coordinates and versions.
        foreach (['msg_entity_channels', 'msg_channel_scopes', 'msg_omnichannel_bindings'] as $table) {
            DB::unprepared("CREATE POLICY realtime_channel_version ON messenger.{$table} FOR SELECT TO messenger_worker
                USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                    AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');");
        }
        $this->installTriggers();
    }

    public static function protect(string $table, string $state): void
    {
        $account = self::ACCOUNT;
        $worker = self::WORKER;
        $producer = self::PRODUCER;
        DB::unprepared("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$table} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON {$table} FROM PUBLIC, messenger_runtime, messenger_worker;
            GRANT INSERT ON {$table} TO messenger_runtime;
            GRANT SELECT, INSERT, UPDATE ({$state}, available_at, lease_token, lease_expires_at, attempts) ON {$table} TO messenger_worker;
            CREATE POLICY intent_produce ON {$table} FOR INSERT TO messenger_runtime, messenger_worker WITH CHECK ({$producer});
            CREATE POLICY intent_worker_produce ON {$table} FOR INSERT TO messenger_worker WITH CHECK ({$worker});
            CREATE POLICY intent_worker_read ON {$table} FOR SELECT TO messenger_worker USING ({$worker});
            CREATE POLICY intent_worker_settle ON {$table} FOR UPDATE TO messenger_worker USING ({$worker}) WITH CHECK ({$worker});
            CREATE POLICY intent_deny_delete ON {$table} FOR DELETE TO messenger_runtime, messenger_worker USING ({$account} AND false);
            CREATE POLICY intent_system_all ON {$table} FOR ALL TO messenger_maintenance, messenger_migrator USING ({$worker}) WITH CHECK ({$worker});");
    }

    public function uninstall(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER realtime_from_message ON messenger.msg_search_index;
            DROP TRIGGER realtime_from_rotation ON messenger.msg_entity_channels;
            DROP TRIGGER realtime_from_entity_revoke ON messenger.msg_entity_subscriptions;
            DROP TRIGGER realtime_from_messenger_rotation ON messenger.msg_channel_scopes;
            DROP FUNCTION messenger.stage_realtime_message_v1(), messenger.stage_realtime_rotation_v1(), messenger.stage_realtime_entity_revoke_v1();
            DROP POLICY realtime_channel_version ON messenger.msg_entity_channels;
            DROP POLICY realtime_channel_version ON messenger.msg_channel_scopes;
            DROP POLICY realtime_channel_version ON messenger.msg_omnichannel_bindings;
            DROP TABLE messenger.msg_realtime_publish_intents;
            SQL);
    }

    private function installTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION messenger.stage_realtime_message_v1() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE version bigint; channel_space text;
            BEGIN
                CASE NEW.space_key
                WHEN 'entity_discussions' THEN
                    channel_space := 'ent';
                    SELECT acl_version INTO STRICT version FROM messenger.msg_entity_channels
                    WHERE chatom_channel_id = NEW.chatom_channel_id FOR SHARE;
                WHEN 'messenger' THEN
                    channel_space := 'msg';
                    SELECT acl_version INTO STRICT version FROM messenger.msg_channel_scopes
                    WHERE chatom_channel_id = NEW.chatom_channel_id FOR SHARE;
                ELSE
                    -- Omnichannel egress has a separate external visitor boundary.
                    RETURN NEW;
                END CASE;

                INSERT INTO messenger.msg_realtime_publish_intents
                    (account_id, company_id, source_event_id, recipient_id, disposition, space, chatom_channel_id, acl_version, event_name)
                VALUES (NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid,
                    coalesce(NEW.company_id, NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid),
                    NEW.message_id, NEW.sender_id, 'deliver', channel_space, NEW.chatom_channel_id, version, 'comms.message.posted');
                RETURN NEW;
            END $$;
            CREATE TRIGGER realtime_from_message AFTER INSERT ON messenger.msg_search_index
                FOR EACH ROW EXECUTE FUNCTION messenger.stage_realtime_message_v1();

            CREATE FUNCTION messenger.stage_realtime_rotation_v1() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                actor uuid := NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid;
                scope_company uuid := coalesce(NEW.company_id, NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid);
            BEGIN
                IF actor IS NULL THEN
                    actor := CASE WHEN TG_ARGV[0] = 'msg' THEN NEW.created_by ELSE NEW.chatom_channel_id END;
                END IF;
                INSERT INTO messenger.msg_realtime_publish_intents
                    (account_id, company_id, source_event_id, recipient_id, disposition, space, chatom_channel_id, acl_version, event_name)
                VALUES (NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid, scope_company,
                    pg_catalog.uuidv7(), actor,
                    'deliver', TG_ARGV[0], NEW.chatom_channel_id, OLD.acl_version, 'comms.channel.rotated');
                RETURN NEW;
            END $$;
            CREATE TRIGGER realtime_from_rotation AFTER UPDATE OF acl_version ON messenger.msg_entity_channels
                FOR EACH ROW WHEN (NEW.acl_version > OLD.acl_version) EXECUTE FUNCTION messenger.stage_realtime_rotation_v1('ent');
            CREATE TRIGGER realtime_from_messenger_rotation AFTER UPDATE OF acl_version ON messenger.msg_channel_scopes
                FOR EACH ROW WHEN (NEW.acl_version > OLD.acl_version) EXECUTE FUNCTION messenger.stage_realtime_rotation_v1('msg');

            CREATE FUNCTION messenger.stage_realtime_entity_revoke_v1() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                scope_company uuid := coalesce(NEW.company_id, NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid);
            BEGIN
                IF (TG_OP = 'UPDATE' AND OLD.is_revoked) THEN
                    RETURN NEW;
                END IF;
                INSERT INTO messenger.msg_realtime_publish_intents
                    (account_id, company_id, source_event_id, recipient_id, disposition, event_name, expires_at)
                VALUES (NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid, scope_company,
                    pg_catalog.uuidv7(), NEW.user_id, 'clear', 'comms.session.revoked', 'infinity');
                RETURN NEW;
            END $$;
            CREATE TRIGGER realtime_from_entity_revoke AFTER INSERT OR UPDATE OF is_revoked ON messenger.msg_entity_subscriptions
                FOR EACH ROW WHEN (NEW.is_revoked) EXECUTE FUNCTION messenger.stage_realtime_entity_revoke_v1();
            SQL);
    }
}
