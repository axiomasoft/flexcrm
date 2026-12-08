<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use Illuminate\Database\Connection;
use LogicException;

final class FeedSchema
{
    public const array TABLES = [
        'feed_post_meta', 'feed_backend_bindings', 'feed_stream_entries', 'feed_post_mentions',
        'feed_announcements_ack', 'feed_announcement_targets', 'feed_post_discussions', 'feed_polls',
        'feed_poll_options', 'feed_poll_participation', 'feed_poll_ballots', 'feed_poll_ephemeral_keys',
        'feed_poll_public_votes', 'activity_stream_entries',
    ];

    public static function requirePostgres19(Connection $db): void
    {
        if ($db->getDriverName() !== 'pgsql' || !$db->getPdo()->inTransaction()
            || (int) $db->scalar("SELECT pg_catalog.current_setting('server_version_num')", [], false) < 190000) {
            throw new LogicException('Feed installation requires PostgreSQL 19 and a migration transaction.');
        }
    }

    public function create(Connection $db): void
    {
        self::requirePostgres19($db);
        $db->unprepared(<<<'SQL'
            SET LOCAL search_path = pg_catalog, feed, ext, pg_temp;
            CREATE TABLE feed.feed_post_meta (
                post_id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                company_id uuid,
                surface_kind text NOT NULL CHECK (surface_kind IN ('company.feed','dept.feed','group.feed','holding.feed')),
                surface_target_id uuid NOT NULL,
                group_id uuid,
                dept_path ext.ltree,
                kind text NOT NULL CHECK (kind IN ('post','announcement','poll')),
                requires_ack boolean NOT NULL DEFAULT false,
                applicable_to_new_hires boolean NOT NULL DEFAULT false,
                ack_deadline_at timestamptz(6),
                ack_valid_until timestamptz(6),
                pinned_until timestamptz(6),
                reminder_schedule_hours smallint[] NOT NULL DEFAULT '{24,72,168}' CHECK (reminder_schedule_hours = '{24,72,168}'),
                reminder_op_ids uuid[] NOT NULL DEFAULT ARRAY[pg_catalog.uuidv7(), pg_catalog.uuidv7(), pg_catalog.uuidv7()],
                scheduled_mask integer NOT NULL DEFAULT 0 CHECK (scheduled_mask BETWEEN 0 AND 7),
                comments_count bigint NOT NULL DEFAULT 0 CHECK (comments_count >= 0),
                last_comment_seq bigint NOT NULL DEFAULT 0 CHECK (last_comment_seq >= 0),
                author_id uuid NOT NULL,
                published_at timestamptz(6) NOT NULL DEFAULT statement_timestamp(),
                updated_at timestamptz(6) NOT NULL DEFAULT statement_timestamp(),
                CHECK (NOT requires_ack OR kind = 'announcement'),
                CHECK ((surface_kind = 'group.feed') = (group_id IS NOT NULL)),
                CHECK ((surface_kind = 'dept.feed') = (dept_path IS NOT NULL)),
                CHECK ((surface_kind = 'holding.feed') = (company_id IS NULL)),
                CHECK (surface_kind <> 'company.feed' OR surface_target_id = company_id),
                CHECK (group_id IS NULL OR surface_target_id = group_id)
            );
            CREATE INDEX feed_post_meta_chronology ON feed.feed_post_meta (company_id, published_at DESC, post_id DESC);
            CREATE TABLE feed.feed_backend_bindings (
                entity_kind text NOT NULL CHECK (entity_kind IN ('post','group','surface')),
                canonical_id uuid NOT NULL,
                driver text NOT NULL CHECK (driver IN ('sockit','chatom_feed')),
                company_id uuid,
                external_id text NOT NULL,
                PRIMARY KEY (entity_kind, canonical_id, driver),
                UNIQUE (entity_kind, driver, external_id)
            );
            CREATE INDEX feed_backend_bindings_company ON feed.feed_backend_bindings (company_id, entity_kind, canonical_id);
            CREATE TABLE feed.feed_stream_entries (
                post_id uuid PRIMARY KEY REFERENCES feed.feed_post_meta ON DELETE CASCADE,
                company_id uuid,
                surface_kind text NOT NULL,
                group_id uuid,
                dept_path ext.ltree,
                kind text NOT NULL,
                requires_ack boolean NOT NULL,
                pinned_until timestamptz(6),
                author_id uuid NOT NULL,
                title text NOT NULL,
                body_plain text,
                body_document jsonb CHECK (jsonb_typeof(body_document) = 'object'),
                is_erased boolean NOT NULL DEFAULT false,
                published_at timestamptz(6) NOT NULL,
                search_vector tsvector GENERATED ALWAYS AS (
                    setweight(to_tsvector('russian', title), 'A') ||
                    setweight(to_tsvector('simple', title), 'A') ||
                    setweight(to_tsvector('russian', coalesce(body_plain,'')), 'B')
                ) STORED
            );
            CREATE INDEX feed_stream_chronology ON feed.feed_stream_entries (company_id, published_at DESC, post_id DESC) WHERE NOT is_erased;
            CREATE INDEX feed_stream_pinned ON feed.feed_stream_entries (pinned_until DESC, published_at DESC, post_id DESC) WHERE NOT is_erased;
            CREATE INDEX feed_stream_search ON feed.feed_stream_entries USING gin (search_vector);
            CREATE INDEX feed_stream_dept ON feed.feed_stream_entries USING gist (dept_path);
            CREATE INDEX feed_stream_title ON feed.feed_stream_entries USING gin (title ext.gin_trgm_ops);
            CREATE TABLE feed.feed_post_mentions (
                post_id uuid REFERENCES feed.feed_post_meta ON DELETE CASCADE,
                company_id uuid,
                mention_type text CHECK (mention_type IN ('user','department','group','all')),
                target_id uuid,
                PRIMARY KEY (post_id, mention_type, target_id)
            );
            CREATE INDEX feed_mentions_target ON feed.feed_post_mentions (mention_type, target_id, post_id);
            CREATE INDEX feed_mentions_company ON feed.feed_post_mentions (company_id, post_id);
            CREATE TABLE feed.feed_announcements_ack (
                post_id uuid REFERENCES feed.feed_post_meta ON DELETE CASCADE,
                company_id uuid,
                user_id uuid,
                acknowledged_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (post_id, user_id)
            );
            CREATE INDEX feed_announcements_ack_company ON feed.feed_announcements_ack (company_id, post_id, user_id);
            CREATE TABLE feed.feed_announcement_targets (
                post_id uuid REFERENCES feed.feed_post_meta ON DELETE CASCADE,
                company_id uuid,
                user_id uuid,
                applicable_to_new_hires boolean NOT NULL DEFAULT false,
                status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','acknowledged','exempt_terminated','exempt_transferred')),
                enrolled_at timestamptz(6) NOT NULL DEFAULT statement_timestamp(),
                acknowledged_at timestamptz(6),
                exempted_at timestamptz(6),
                reminder_schedule_hours smallint[] NOT NULL DEFAULT '{24,72,168}' CHECK (reminder_schedule_hours = '{24,72,168}'),
                reminder_delivered_mask integer NOT NULL DEFAULT 0 CHECK (reminder_delivered_mask BETWEEN 0 AND 7),
                reminder_count smallint NOT NULL DEFAULT 0 CHECK (reminder_count BETWEEN 0 AND 3),
                last_reminded_at timestamptz(6),
                next_reminder_at timestamptz(6),
                PRIMARY KEY (post_id, user_id)
            ) WITH (fillfactor=80);
            CREATE INDEX feed_targets_pending ON feed.feed_announcement_targets (next_reminder_at, post_id)
                WHERE status = 'pending' AND next_reminder_at IS NOT NULL;
            CREATE INDEX feed_targets_user ON feed.feed_announcement_targets (user_id, post_id) WHERE status = 'pending';
            CREATE INDEX feed_targets_company ON feed.feed_announcement_targets (company_id, post_id, user_id);
            CREATE TABLE feed.feed_post_discussions (
                post_id uuid PRIMARY KEY REFERENCES feed.feed_post_meta ON DELETE CASCADE,
                company_id uuid,
                chatom_channel_id uuid NOT NULL UNIQUE
            );
            CREATE INDEX feed_post_discussions_company ON feed.feed_post_discussions (company_id, post_id);
            SQL);
        (new PollSchema())->create($db);
        (new FeedActivitySchema())->create($db);
        $deferDefinerOwnership = config('provisioning.staging_database') === $db->getDatabaseName();
        (new FeedAudienceFunctions())->create($db, $deferDefinerOwnership);
        (new FeedPolicies())->install($db);
        (new FeedMembershipFunctions())->create($db, $deferDefinerOwnership);
    }

    public function drop(Connection $db): void
    {
        self::requirePostgres19($db);
        $db->unprepared('DROP FUNCTION feed.sync_feed_announcement_membership_v1(uuid, text); DROP FUNCTION feed.search_feed_ids_v1(text, integer); DROP FUNCTION feed.feed_announcement_audience_v1(uuid);');
        foreach (array_reverse(self::TABLES) as $table) {
            $db->unprepared("DROP TABLE feed.{$table}");
        }
        $db->unprepared('DROP FUNCTION feed.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid);
            DROP FUNCTION feed.feed_department_matches_v1(uuid, uuid, ext.ltree);
            DROP FUNCTION feed.forbid_public_vote_on_anonymous_poll();
            DROP FUNCTION feed.keep_poll_identity_v1();');
    }
}
