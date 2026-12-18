<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use Illuminate\Support\Facades\DB;

final class NotificationDispatchFunction
{
    public function install(bool $expanded = false): void
    {
        $sql = <<<'SQL'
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
            SQL;
        if ($expanded) {
            $sql = $this->expanded($sql);
        }
        DB::unprepared($sql);
    }

    private function expanded(string $sql): string
    {
        $sql = strtr($sql, [
            'CREATE FUNCTION notifications.dispatch_notification_' => 'CREATE OR REPLACE FUNCTION notifications.dispatch_notification_',
            'notifications.ntf_preferences' => 'notifications.preferences',
            'notifications.ntf_notifications' => 'notifications.notifications',
            'notifications.ntf_realtime_delivery_intents' => 'notifications.realtime_delivery_intents',
            "'role_revoke', 'hitl')" => "'role_revoke', 'hitl', 'webhook_subscription_paused')",
            "    local_minute int;\n    start_minute int;\n    end_minute int;\n    quiet_delay interval;\n" => '',
            'digest text;' => "in_app_mode text;\n    email_mode text;\n    in_app_due timestamptz;",
            'SELECT digest_mode, quiet_hours_json INTO digest, quiet' => "SELECT coalesce(channel_modes->>'in_app', digest_mode), coalesce(channel_modes->>'email', digest_mode), quiet_hours_json INTO in_app_mode, email_mode, quiet",
            "IF digest = 'off' AND p_urgency = 'ambient_digest' THEN" => "IF in_app_mode = 'off' AND email_mode = 'off' AND p_urgency = 'ambient_digest' THEN",
            "IF p_realtime AND (p_urgency <> 'ambient_digest' OR due IS NULL) THEN" => "IF p_realtime AND (mandatory OR coalesce(in_app_mode, 'instant') <> 'off') THEN",
            "urgency = 'ambient_digest' AND digest_mode = 'off'" => "urgency = 'ambient_digest' AND in_app_mode = 'off' AND email_mode = 'off'",
            'payload_json, digest_due_at)' => 'payload_json, digest_due_at, updated_at)',
            'p_key, p_payload, due)' => 'p_key, p_payload, due, statement_timestamp())',
            'NULL, p_payload, due)' => 'NULL, p_payload, due, statement_timestamp())',
            'recipient, category, urgency, mandatory, NULL, payload, due' => 'recipient, category, urgency, mandatory, NULL, payload, due, statement_timestamp()',
            'recipient, category, urgency, mandatory, coalescing_key, item_count, payload, due' => 'recipient, category, urgency, mandatory, coalescing_key, item_count, payload, due, statement_timestamp()',
            'updated_at = pg_catalog.clock_timestamp()' => 'updated_at = statement_timestamp()',
            'actionable.urgency, actionable.due, actionable.mandatory' => 'actionable.urgency, actionable.due, actionable.mandatory, actionable.in_app_mode, actionable.in_app_due',
            'recipient_id, delivery_mode, payload_json, is_mandatory_immediate)' => 'recipient_id, delivery_mode, payload_json, is_mandatory_immediate, available_at, expires_at)',
            "VALUES (account, p_company, p_source, p_recipient, 'user_private', '{}', mandatory)" => "VALUES (account, p_company, p_source, p_recipient, 'user_private', '{}', mandatory, coalesce(in_app_due, statement_timestamp()), coalesce(in_app_due, statement_timestamp()) + interval '5 minutes')",
            "SELECT account, p_company, source, recipient, 'user_private', '{}'::jsonb, mandatory" => "SELECT account, p_company, source, recipient, 'user_private', '{}'::jsonb, mandatory, in_app_due, in_app_due + interval '5 minutes'",
            "WHERE p_realtime AND (urgency <> 'ambient_digest' OR due IS NULL)" => "WHERE p_realtime AND (mandatory OR in_app_mode <> 'off')",
        ]);
        // Keep the historical definition used by migration 37 intact. The expand installs
        // the IANA-aware scheduling function once and uses it from both dispatch paths.
        $sql = preg_replace(
            '~        IF quiet IS NOT NULL THEN.*?\n    END IF;\n\n    IF p_key~s',
            <<<'SQL'
                    in_app_due := notifications.delivery_due_v2(coalesce(in_app_mode, 'instant'), quiet, statement_timestamp(), statement_timestamp());
                    IF email_mode IN ('hourly', 'daily') THEN
                        due := notifications.delivery_due_v2(email_mode, quiet, statement_timestamp(), statement_timestamp());
                    ELSIF email_mode IS DISTINCT FROM 'off' AND quiet IS NOT NULL THEN
                        due := nullif(notifications.delivery_due_v2('instant', quiet, statement_timestamp(), statement_timestamp()), statement_timestamp());
                    END IF;
                END IF;

                IF p_key
                SQL,
            $sql, 1, $single,
        );
        $sql = preg_replace(
            '~\), pref AS \(.*?\), fresh AS \(\n\s+SELECT timed\.\*,.*?END AS due\n\s+FROM timed~s',
            <<<'SQL'
                    ), pref AS (
                        SELECT n.*, p.quiet_hours_json,
                            coalesce(p.channel_modes->>'in_app', p.digest_mode, 'instant') AS in_app_mode,
                            coalesce(p.channel_modes->>'email', p.digest_mode, 'instant') AS email_mode
                        FROM normalized n
                        LEFT JOIN notifications.preferences p ON p.user_id = n.recipient AND p.category = n.category
                    ), timed AS (
                        SELECT pref.*,
                            CASE WHEN mandatory THEN statement_timestamp()
                                ELSE notifications.delivery_due_v2(in_app_mode, quiet_hours_json, statement_timestamp(), statement_timestamp()) END AS in_app_due,
                            CASE WHEN mandatory OR email_mode = 'off' THEN NULL
                                 WHEN email_mode IN ('hourly', 'daily') THEN notifications.delivery_due_v2(email_mode, quiet_hours_json, statement_timestamp(), statement_timestamp())
                                 WHEN quiet_hours_json IS NOT NULL THEN nullif(notifications.delivery_due_v2('instant', quiet_hours_json, statement_timestamp(), statement_timestamp()), statement_timestamp())
                            END AS due
                        FROM pref
                    ), fresh AS (
                        SELECT timed.* FROM timed
                SQL,
            $sql, 1, $batch,
        );
        if ($single !== 1 || $batch !== 1 || $sql === null) {
            throw new \LogicException('Notification expansion did not match the historical dispatch functions.');
        }

        return self::deliveryDueSql().$sql;
    }

    private static function deliveryDueSql(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION notifications.delivery_due_v2(p_mode text, p_quiet jsonb, p_at timestamptz, p_created timestamptz)
            RETURNS timestamptz LANGUAGE plpgsql STABLE SET search_path = pg_catalog, pg_temp AS $$
            DECLARE
                zone_name text := coalesce(p_quiet->>'timezone', 'UTC');
                target_wall timestamp;
                window_at timestamptz;
                due_at timestamptz := p_at;
                start_minute int := (p_quiet->>'start_minute')::int;
                end_minute int := (p_quiet->>'end_minute')::int;
                local_minute int;
            BEGIN
                IF p_mode = 'off' THEN RETURN NULL; END IF;
                IF p_mode IN ('hourly', 'daily') THEN
                    target_wall := CASE p_mode WHEN 'hourly'
                        THEN date_trunc('hour', p_created AT TIME ZONE zone_name) + interval '1 hour'
                        ELSE date_trunc('day', p_created AT TIME ZONE zone_name) + interval '1 day' END;
                    SELECT candidate INTO window_at FROM generate_series(
                        date_trunc('minute', p_created, 'UTC') + interval '1 minute', p_created + interval '3 days', interval '1 minute'
                    ) AS ticks(candidate)
                    WHERE candidate AT TIME ZONE zone_name >= target_wall
                    ORDER BY candidate LIMIT 1;
                    IF window_at IS NULL THEN RAISE EXCEPTION 'local notification window did not terminate'; END IF;
                    due_at := greatest(p_at, window_at);
                END IF;
                local_minute := extract(hour FROM due_at AT TIME ZONE zone_name)::int * 60
                    + extract(minute FROM due_at AT TIME ZONE zone_name)::int;
                IF (start_minute < end_minute AND local_minute >= start_minute AND local_minute < end_minute)
                    OR (start_minute > end_minute AND (local_minute >= start_minute OR local_minute < end_minute)) THEN
                    SELECT candidate INTO due_at FROM generate_series(
                        date_trunc('minute', due_at, 'UTC') + interval '1 minute', due_at + interval '3 days', interval '1 minute'
                    ) AS ticks(candidate)
                    CROSS JOIN LATERAL (SELECT extract(hour FROM candidate AT TIME ZONE zone_name)::int * 60
                        + extract(minute FROM candidate AT TIME ZONE zone_name)::int AS minute) local_time
                    WHERE NOT ((start_minute < end_minute AND minute >= start_minute AND minute < end_minute)
                        OR (start_minute > end_minute AND (minute >= start_minute OR minute < end_minute)))
                    ORDER BY candidate LIMIT 1;
                    IF due_at IS NULL THEN RAISE EXCEPTION 'quiet period did not terminate'; END IF;
                END IF;
                RETURN due_at;
            END $$;
            REVOKE ALL ON FUNCTION notifications.delivery_due_v2(text, jsonb, timestamptz, timestamptz) FROM PUBLIC;
            ALTER FUNCTION notifications.delivery_due_v2(text, jsonb, timestamptz, timestamptz) OWNER TO messenger_owner;

            SQL;
    }
}
