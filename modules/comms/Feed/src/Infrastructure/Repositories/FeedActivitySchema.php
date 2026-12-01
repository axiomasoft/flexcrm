<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Illuminate\Database\Connection;

final class FeedActivitySchema
{
    public function create(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            CREATE TABLE social.activity_stream_entries (
                occurred_at timestamptz(6) NOT NULL,
                id uuid NOT NULL DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                source_domain text NOT NULL CHECK (source_domain IN ('social','crm','vaulter')),
                source_event_id uuid NOT NULL,
                entity_type text NOT NULL,
                entity_id uuid NOT NULL,
                visibility_scope text NOT NULL CHECK (visibility_scope IN ('personal','company','department','group')),
                recipient_user_id uuid,
                group_id uuid,
                dept_path ext.ltree,
                summary_json jsonb NOT NULL CHECK (jsonb_typeof(summary_json) = 'object'),
                revoked_at timestamptz(6),
                PRIMARY KEY (occurred_at, id),
                UNIQUE NULLS NOT DISTINCT (occurred_at, source_event_id, visibility_scope, recipient_user_id),
                CHECK ((visibility_scope = 'personal') = (recipient_user_id IS NOT NULL)),
                CHECK ((visibility_scope = 'group') = (group_id IS NOT NULL)),
                CHECK ((visibility_scope = 'department') = (dept_path IS NOT NULL))
            ) PARTITION BY RANGE (occurred_at);
            CREATE INDEX feed_activity_lookup ON social.activity_stream_entries (company_id, occurred_at DESC, id DESC) WHERE revoked_at IS NULL;
            DO $$
            DECLARE start_month date;
            DECLARE end_month date;
            DECLARE partition_name text;
            BEGIN
                FOR offset_month IN -1..12 LOOP
                    start_month := date_trunc('month', timezone('UTC', now()))::date + make_interval(months => offset_month);
                    end_month := start_month + interval '1 month';
                    partition_name := 'activity_stream_entries_' || to_char(start_month, 'YYYYMM');
                    EXECUTE format('CREATE TABLE social.%I PARTITION OF social.activity_stream_entries FOR VALUES FROM (%L) TO (%L)',
                        partition_name, start_month::text || ' 00:00:00+00', end_month::text || ' 00:00:00+00');
                    EXECUTE format('ALTER TABLE social.%I ENABLE ROW LEVEL SECURITY', partition_name);
                    EXECUTE format('ALTER TABLE social.%I FORCE ROW LEVEL SECURITY', partition_name);
                    EXECUTE format('REVOKE ALL ON social.%I FROM PUBLIC, comms_social_runtime, comms_social_worker', partition_name);
                END LOOP;
            END $$;
            SQL);
    }
}
