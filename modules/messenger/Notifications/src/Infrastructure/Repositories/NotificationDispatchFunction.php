<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class NotificationDispatchFunction
{
    public function install(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION notifications.dispatch_notification_v1(p_source uuid, p_recipient uuid, p_company uuid,
                p_category text, p_urgency text, p_key text, p_payload jsonb, p_realtime boolean) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                mandatory boolean;
                digest text;
                quiet jsonb;
                local_minute int;
                start_minute int;
                end_minute int;
                quiet_delay interval;
                due timestamptz;
            BEGIN
                IF account IS NULL OR (session_user NOT IN ('messenger_runtime', 'messenger_worker')) THEN
                    RAISE EXCEPTION 'notification producer denied' USING ERRCODE = '42501';
                END IF;
                IF EXISTS (
                    SELECT 1 FROM notifications.ntf_notifications
                    WHERE recipient_id = p_recipient
                      AND (source_event_id = p_source
                           OR latest_source_event_id = p_source
                           OR coalesced_source_event_ids @> ARRAY[p_source])
                ) THEN
                    RETURN false;
                END IF;

                mandatory := p_urgency = 'mandatory_immediate' OR p_category IN ('requires_ack', 'security', 'role_revoke', 'hitl');
                IF mandatory THEN
                    p_urgency := 'mandatory_immediate';
                    p_key := NULL;
                ELSE
                    SELECT digest_mode, quiet_hours_json INTO digest, quiet
                        FROM notifications.ntf_preferences WHERE user_id = p_recipient AND category = p_category;
                    IF digest = 'off' AND p_urgency = 'ambient_digest' THEN
                        RETURN true;
                    END IF;

                    IF quiet IS NOT NULL THEN
                        local_minute := extract(hour from (pg_catalog.clock_timestamp() AT TIME ZONE (quiet->>'timezone')))::int * 60
                            + extract(minute from (pg_catalog.clock_timestamp() AT TIME ZONE (quiet->>'timezone')))::int;
                        start_minute := (quiet->>'start_minute')::int;
                        end_minute := (quiet->>'end_minute')::int;
                        IF (start_minute < end_minute AND local_minute >= start_minute AND local_minute < end_minute)
                            OR (start_minute > end_minute AND (local_minute >= start_minute OR local_minute < end_minute)) THEN
                            quiet_delay := pg_catalog.make_interval(mins => (end_minute - local_minute + 1440) % 1440);
                        END IF;
                    END IF;

                    due := CASE WHEN p_urgency = 'ambient_digest' THEN CASE digest
                        WHEN 'hourly' THEN pg_catalog.date_trunc('hour', pg_catalog.clock_timestamp(), 'UTC') + interval '1 hour'
                        WHEN 'daily' THEN pg_catalog.date_trunc('day', pg_catalog.clock_timestamp(), 'UTC') + interval '1 day'
                        ELSE NULL
                    END END;
                    IF quiet_delay IS NOT NULL AND digest IS DISTINCT FROM 'off' THEN
                        due := greatest(due, pg_catalog.clock_timestamp() + quiet_delay);
                    END IF;
                END IF;

                IF p_key IS NOT NULL THEN
                    p_key := coalesce(p_company::text, 'holding') || ':' || p_category || ':' || p_key;
                END IF;

                BEGIN
                    IF p_key IS NOT NULL THEN
                        INSERT INTO notifications.ntf_notifications AS current
                            (account_id, company_id, source_event_id, latest_source_event_id, coalesced_source_event_ids,
                             recipient_id, category, urgency, is_mandatory_immediate, coalescing_key, payload_json, digest_due_at)
                        VALUES (account, p_company, p_source, p_source, ARRAY[p_source],
                                p_recipient, p_category, p_urgency, mandatory, p_key, p_payload, due)
                        ON CONFLICT (recipient_id, coalescing_key) WHERE read_at IS NULL AND coalescing_key IS NOT NULL
                        DO UPDATE SET latest_source_event_id = EXCLUDED.latest_source_event_id,
                            coalesced_source_event_ids = current.coalesced_source_event_ids || EXCLUDED.source_event_id,
                            item_count = current.item_count + 1,
                            payload_json = EXCLUDED.payload_json,
                            updated_at = pg_catalog.clock_timestamp(),
                            digest_due_at = EXCLUDED.digest_due_at,
                            emailed_at = NULL
                        WHERE NOT (current.coalesced_source_event_ids @> ARRAY[EXCLUDED.source_event_id]);
                    ELSE
                        INSERT INTO notifications.ntf_notifications
                            (account_id, company_id, source_event_id, latest_source_event_id, coalesced_source_event_ids,
                             recipient_id, category, urgency, is_mandatory_immediate, coalescing_key, payload_json, digest_due_at)
                        VALUES (account, p_company, p_source, p_source, ARRAY[p_source],
                                p_recipient, p_category, p_urgency, mandatory, NULL, p_payload, due)
                        ON CONFLICT (source_event_id, recipient_id) DO NOTHING;
                    END IF;
                    IF NOT FOUND THEN
                        RETURN false;
                    END IF;
                EXCEPTION WHEN unique_violation THEN
                    RETURN false;
                END;

                IF p_realtime AND (p_urgency <> 'ambient_digest' OR due IS NULL) THEN
                    INSERT INTO notifications.ntf_realtime_delivery_intents
                        (account_id, company_id, source_event_id, recipient_id, delivery_mode, payload_json, is_mandatory_immediate)
                    VALUES (account, p_company, p_source, p_recipient, 'user_private', '{}', mandatory)
                    ON CONFLICT DO NOTHING;
                END IF;
                RETURN true;
            END $$;
            REVOKE ALL ON FUNCTION notifications.dispatch_notification_v1(uuid, uuid, uuid, text, text, text, jsonb, boolean) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION notifications.dispatch_notification_v1(uuid, uuid, uuid, text, text, text, jsonb, boolean)
                TO messenger_runtime, messenger_worker;
            ALTER FUNCTION notifications.dispatch_notification_v1(uuid, uuid, uuid, text, text, text, jsonb, boolean) OWNER TO messenger_owner;
            SQL);
    }
}
