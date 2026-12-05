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

            CREATE FUNCTION notifications.dispatch_notification_batch_v1(p_company uuid, p_items jsonb, p_realtime boolean)
                RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                account uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
                accepted integer := 0;
                fallback_item record;
            BEGIN
                IF account IS NULL OR (session_user NOT IN ('messenger_runtime', 'messenger_worker')) THEN
                    RAISE EXCEPTION 'notification producer denied' USING ERRCODE = '42501';
                END IF;
                IF p_items IS NULL OR pg_catalog.jsonb_typeof(p_items) <> 'array'
                    OR pg_catalog.jsonb_array_length(p_items) NOT BETWEEN 1 AND 500 THEN
                    RAISE EXCEPTION 'notification batch rejected' USING ERRCODE = '22023';
                END IF;

                BEGIN
                    WITH raw AS (
                        SELECT (item->>'source')::uuid AS source,
                            (item->>'recipient')::uuid AS recipient,
                            item->>'category' AS category,
                            item->>'urgency' AS urgency,
                            NULLIF(item->>'key', '') AS coalescing_key,
                            item->'payload' AS payload,
                            input.ord
                        FROM pg_catalog.jsonb_array_elements(p_items) WITH ORDINALITY AS input(item, ord)
                    ), normalized AS (
                        SELECT source, recipient, category, payload, ord,
                            (urgency = 'mandatory_immediate' OR category IN ('requires_ack', 'security', 'role_revoke', 'hitl')) AS mandatory,
                            CASE WHEN urgency = 'mandatory_immediate' OR category IN ('requires_ack', 'security', 'role_revoke', 'hitl')
                                THEN 'mandatory_immediate' ELSE urgency END AS urgency,
                            CASE WHEN urgency = 'mandatory_immediate' OR category IN ('requires_ack', 'security', 'role_revoke', 'hitl')
                                THEN NULL
                                ELSE CASE WHEN coalescing_key IS NULL THEN NULL
                                    ELSE coalesce(p_company::text, 'holding') || ':' || category || ':' || coalescing_key END
                            END AS coalescing_key
                        FROM raw
                    ), pref AS (
                        SELECT n.*, p.digest_mode, p.quiet_hours_json,
                            extract(hour FROM (pg_catalog.clock_timestamp() AT TIME ZONE (p.quiet_hours_json->>'timezone')))::int * 60
                                + extract(minute FROM (pg_catalog.clock_timestamp() AT TIME ZONE (p.quiet_hours_json->>'timezone')))::int AS quiet_minute,
                            (p.quiet_hours_json->>'start_minute')::int AS quiet_start,
                            (p.quiet_hours_json->>'end_minute')::int AS quiet_end
                        FROM normalized n
                        LEFT JOIN notifications.ntf_preferences p ON p.user_id = n.recipient AND p.category = n.category
                    ), timed AS (
                        SELECT pref.*,
                            CASE WHEN pref.mandatory OR pref.quiet_hours_json IS NULL THEN NULL
                                WHEN (quiet_start < quiet_end AND quiet_minute >= quiet_start AND quiet_minute < quiet_end)
                                    OR (quiet_start > quiet_end AND (quiet_minute >= quiet_start OR quiet_minute < quiet_end))
                                THEN pg_catalog.make_interval(mins => (quiet_end - quiet_minute + 1440) % 1440)
                            END AS quiet_delay,
                            CASE WHEN pref.mandatory THEN NULL
                                WHEN pref.urgency = 'ambient_digest' THEN CASE pref.digest_mode
                                    WHEN 'hourly' THEN pg_catalog.date_trunc('hour', pg_catalog.clock_timestamp(), 'UTC') + interval '1 hour'
                                    WHEN 'daily' THEN pg_catalog.date_trunc('day', pg_catalog.clock_timestamp(), 'UTC') + interval '1 day'
                                    ELSE NULL
                                END
                            END AS base_due
                        FROM pref
                    ), fresh AS (
                        SELECT timed.*,
                            CASE WHEN quiet_delay IS NOT NULL AND digest_mode IS DISTINCT FROM 'off'
                                THEN greatest(base_due, pg_catalog.clock_timestamp() + quiet_delay)
                                ELSE base_due
                            END AS due
                        FROM timed
                        WHERE NOT EXISTS (
                            SELECT 1 FROM notifications.ntf_notifications existing
                            WHERE existing.recipient_id = timed.recipient
                              AND (existing.source_event_id = timed.source
                                   OR existing.latest_source_event_id = timed.source
                                   OR existing.coalesced_source_event_ids @> ARRAY[timed.source])
                        )
                    ), suppressed AS (
                        SELECT DISTINCT ON (recipient, source) fresh.*
                        FROM fresh
                        WHERE NOT mandatory AND urgency = 'ambient_digest' AND digest_mode = 'off'
                        ORDER BY recipient, source, ord
                    ), actionable AS (
                        SELECT DISTINCT ON (recipient, source) fresh.*
                        FROM fresh
                        WHERE NOT COALESCE(NOT mandatory AND urgency = 'ambient_digest' AND digest_mode = 'off', false)
                        ORDER BY recipient, source, ord
                    ), folded AS (
                        SELECT recipient, coalescing_key,
                            (array_agg(source ORDER BY ord))[1] AS source_event_id,
                            (array_agg(source ORDER BY ord DESC))[1] AS latest_source_event_id,
                            array_agg(source ORDER BY ord) AS sources,
                            (array_agg(category ORDER BY ord DESC))[1] AS category,
                            (array_agg(urgency ORDER BY ord DESC))[1] AS urgency,
                            (array_agg(mandatory ORDER BY ord DESC))[1] AS mandatory,
                            (array_agg(payload ORDER BY ord DESC))[1] AS payload,
                            (array_agg(due ORDER BY ord DESC))[1] AS due,
                            count(*)::integer AS item_count
                        FROM actionable
                        WHERE coalescing_key IS NOT NULL
                        GROUP BY recipient, coalescing_key
                    ), plain_ok AS (
                        INSERT INTO notifications.ntf_notifications
                            (account_id, company_id, source_event_id, latest_source_event_id, coalesced_source_event_ids,
                             recipient_id, category, urgency, is_mandatory_immediate, coalescing_key, payload_json, digest_due_at)
                        SELECT account, p_company, source, source, ARRAY[source],
                            recipient, category, urgency, mandatory, NULL, payload, due
                        FROM actionable
                        WHERE coalescing_key IS NULL
                        ON CONFLICT (source_event_id, recipient_id) DO NOTHING
                        RETURNING source_event_id, recipient_id
                    ), keyed_ok AS (
                        INSERT INTO notifications.ntf_notifications AS current
                            (account_id, company_id, source_event_id, latest_source_event_id, coalesced_source_event_ids,
                             recipient_id, category, urgency, is_mandatory_immediate, coalescing_key, item_count, payload_json, digest_due_at)
                        SELECT account, p_company, source_event_id, latest_source_event_id, sources,
                            recipient, category, urgency, mandatory, coalescing_key, item_count, payload, due
                        FROM folded
                        ON CONFLICT (recipient_id, coalescing_key) WHERE read_at IS NULL AND coalescing_key IS NOT NULL
                        DO UPDATE SET latest_source_event_id = EXCLUDED.latest_source_event_id,
                            coalesced_source_event_ids = current.coalesced_source_event_ids || ARRAY(
                                SELECT incoming.source
                                FROM pg_catalog.unnest(EXCLUDED.coalesced_source_event_ids) AS incoming(source)
                                WHERE NOT (current.coalesced_source_event_ids @> ARRAY[incoming.source])
                            ),
                            item_count = current.item_count + (
                                SELECT count(*)::integer
                                FROM pg_catalog.unnest(EXCLUDED.coalesced_source_event_ids) AS incoming(source)
                                WHERE NOT (current.coalesced_source_event_ids @> ARRAY[incoming.source])
                            ),
                            payload_json = EXCLUDED.payload_json,
                            updated_at = pg_catalog.clock_timestamp(),
                            digest_due_at = EXCLUDED.digest_due_at,
                            emailed_at = NULL
                        WHERE EXISTS (
                            SELECT 1 FROM pg_catalog.unnest(EXCLUDED.coalesced_source_event_ids) AS incoming(source)
                            WHERE NOT (current.coalesced_source_event_ids @> ARRAY[incoming.source])
                        )
                        RETURNING recipient_id, coalescing_key
                    ), applied AS (
                        SELECT actionable.source, actionable.recipient, actionable.urgency, actionable.due, actionable.mandatory
                        FROM actionable
                        JOIN plain_ok ON plain_ok.source_event_id = actionable.source AND plain_ok.recipient_id = actionable.recipient
                        UNION ALL
                        SELECT actionable.source, actionable.recipient, actionable.urgency, actionable.due, actionable.mandatory
                        FROM actionable
                        JOIN keyed_ok ON keyed_ok.recipient_id = actionable.recipient
                            AND keyed_ok.coalescing_key = actionable.coalescing_key
                    ), intents AS (
                        INSERT INTO notifications.ntf_realtime_delivery_intents
                            (account_id, company_id, source_event_id, recipient_id, delivery_mode, payload_json, is_mandatory_immediate)
                        SELECT account, p_company, source, recipient, 'user_private', '{}'::jsonb, mandatory
                        FROM applied
                        WHERE p_realtime AND (urgency <> 'ambient_digest' OR due IS NULL)
                        ON CONFLICT DO NOTHING
                        RETURNING 1
                    )
                    SELECT (SELECT count(*)::integer FROM suppressed)
                        + (SELECT count(*)::integer FROM applied)
                        + CASE WHEN (SELECT count(*) FROM intents) >= 0 THEN 0 ELSE 0 END
                    INTO accepted;
                EXCEPTION WHEN unique_violation THEN
                    -- A concurrent (source_event_id, recipient_id) race on keyed_ok must not
                    -- discard the rest of the batch: fall back to per-item dispatch inside the same call.
                    accepted := 0;
                    FOR fallback_item IN
                        SELECT (item->>'source')::uuid AS source,
                            (item->>'recipient')::uuid AS recipient,
                            item->>'category' AS category,
                            item->>'urgency' AS urgency,
                            NULLIF(item->>'key', '') AS coalescing_key,
                            item->'payload' AS payload
                        FROM pg_catalog.jsonb_array_elements(p_items) WITH ORDINALITY AS input(item, ord)
                        ORDER BY input.ord
                    LOOP
                        IF notifications.dispatch_notification_v1(
                            fallback_item.source,
                            fallback_item.recipient,
                            p_company,
                            fallback_item.category,
                            fallback_item.urgency,
                            fallback_item.coalescing_key,
                            fallback_item.payload,
                            p_realtime
                        ) THEN
                            accepted := accepted + 1;
                        END IF;
                    END LOOP;
                END;

                RETURN accepted;
            END $$;
            REVOKE ALL ON FUNCTION notifications.dispatch_notification_batch_v1(uuid, jsonb, boolean) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION notifications.dispatch_notification_batch_v1(uuid, jsonb, boolean)
                TO messenger_runtime, messenger_worker;
            ALTER FUNCTION notifications.dispatch_notification_batch_v1(uuid, jsonb, boolean) OWNER TO messenger_owner;
            SQL);
    }
}
