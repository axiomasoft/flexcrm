<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Domain\AckReminder;

final readonly class PgAnnouncementTargets implements AnnouncementTargets
{
    public function __construct(private FeedDatabase $database) {}

    public function acknowledge(string $postId, string $actorId): array
    {
        $db = $this->database->connection();
        $row = $db->selectOne(<<<'SQL'
            WITH target AS MATERIALIZED (
                SELECT p.post_id, t.user_id, p.company_id
                FROM social.feed_post_meta p
                JOIN social.feed_announcement_targets t ON t.post_id = p.post_id
                WHERE p.post_id = ? AND t.user_id = ? AND t.status = 'pending'
                  AND p.requires_ack AND p.company_id = t.company_id
                  AND p.company_id = (SELECT nullif(current_setting('flexcrm.company_id', true), ''))::uuid
                  AND (p.ack_valid_until IS NULL OR p.ack_valid_until > statement_timestamp())
                FOR UPDATE OF t
            ), inserted AS (
                INSERT INTO social.feed_announcements_ack (post_id, user_id, company_id)
                SELECT post_id, user_id, company_id FROM target
                ON CONFLICT (post_id, user_id) DO NOTHING
                RETURNING post_id, user_id, acknowledged_at, true AS newly_acknowledged
            ), marked AS (
                UPDATE social.feed_announcement_targets t
                SET status = 'acknowledged', acknowledged_at = i.acknowledged_at, next_reminder_at = NULL
                FROM inserted i WHERE t.post_id = i.post_id AND t.user_id = i.user_id AND t.status = 'pending'
                RETURNING t.post_id, t.user_id
            )
            SELECT i.acknowledged_at, i.newly_acknowledged
            FROM inserted i JOIN marked m USING (post_id, user_id)
            UNION ALL
            SELECT a.acknowledged_at, false FROM social.feed_announcements_ack a
            WHERE a.post_id = ? AND a.user_id = ? AND NOT EXISTS (SELECT 1 FROM inserted)
            SQL, [$postId, $actorId, $postId, $actorId], false);

        // A waiter behind an uncommitted ON CONFLICT winner needs a fresh READ COMMITTED snapshot.
        $row ??= $db->selectOne('SELECT acknowledged_at, false AS newly_acknowledged
            FROM social.feed_announcements_ack WHERE post_id = ? AND user_id = ?', [$postId, $actorId], false);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.announcement_target_not_found', 'Announcement target not found.');
        }

        return ['acknowledged_at' => $row->acknowledged_at, 'newly_acknowledged' => $row->newly_acknowledged === true];
    }

    public function reminderSchedule(string $postId, string $authorId): array
    {
        $row = $this->database->connection()->selectOne('SELECT published_at, scheduled_mask, to_json(reminder_op_ids)::text AS operation_ids
            FROM social.feed_post_meta WHERE post_id = ? AND author_id = ? AND requires_ack
            AND company_id = (SELECT nullif(current_setting(\'flexcrm.company_id\', true), \'\'))::uuid', [$postId, $authorId], false);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.announcement_not_found', 'Announcement not found.');
        }

        return ['published_at' => $row->published_at, 'scheduled_mask' => (int) $row->scheduled_mask,
            'operation_ids' => json_decode($row->operation_ids, true, flags: JSON_THROW_ON_ERROR)];
    }

    public function markScheduled(string $postId, int $count, string $authorId): void
    {
        $mask = 1 << ($count - 1);
        $this->database->connection()->update('UPDATE social.feed_post_meta
            SET scheduled_mask = scheduled_mask | ?::integer
            WHERE post_id = ? AND author_id = ? AND requires_ack AND (scheduled_mask & ?::integer) = 0',
            [$mask, $postId, $authorId, $mask]);
    }

    public function applyReminder(string $postId, int $count, int $limit): array
    {
        $mask = 1 << ($count - 1);
        $hours = AckReminder::HOURS[$count];
        $rows = $this->database->connection()->select(<<<'SQL'
            WITH candidates AS (
                SELECT t.post_id, t.user_id, p.published_at, p.reminder_schedule_hours AS hours
                FROM social.feed_announcement_targets t JOIN social.feed_post_meta p ON p.post_id = t.post_id
                WHERE t.post_id = ? AND t.status = 'pending' AND (t.reminder_delivered_mask & ?::integer) = 0
                  AND t.enrolled_at <= p.published_at + make_interval(hours => ?)
                  AND p.published_at + make_interval(hours => ?) <= statement_timestamp()
                  AND (p.ack_valid_until IS NULL OR p.ack_valid_until > statement_timestamp())
                ORDER BY t.user_id LIMIT ? FOR UPDATE OF t
            )
            UPDATE social.feed_announcement_targets t SET reminder_count = greatest(t.reminder_count, ?::smallint),
                last_reminded_at = statement_timestamp(), reminder_delivered_mask = t.reminder_delivered_mask | ?::integer,
                next_reminder_at = (
                    SELECT min(c.published_at + make_interval(hours => slot))
                    FROM unnest(c.hours) WITH ORDINALITY AS slots(slot, ordinal)
                    WHERE ((t.reminder_delivered_mask | ?::integer) & (1 << (ordinal::int - 1))) = 0
                      AND c.published_at + make_interval(hours => slot) >= t.enrolled_at
                )
            FROM candidates c
            WHERE t.post_id = c.post_id AND t.user_id = c.user_id AND t.status = 'pending'
            RETURNING t.user_id
            SQL, [$postId, $mask, $hours, $hours, $limit, $count, $mask, $mask], false);

        return array_map(static fn (object $row): string => $row->user_id, $rows);
    }

    public function syncMembership(string $event, string $userId, string $companyId): void
    {
        $db = $this->database->connection();
        if ($event === 'org.user.deactivated') {
            $db->update("UPDATE social.feed_announcement_targets SET status = 'exempt_terminated',
                exempted_at = statement_timestamp(), next_reminder_at = NULL WHERE user_id = ? AND company_id = ? AND status = 'pending'",
                [$userId, $companyId]);
            return;
        }

        $db->selectOne('SELECT social.sync_feed_announcement_membership_v1(?::uuid, ?)', [$userId, $event], false);
    }

    public function ackReport(string $postId, string $actorId, bool $canPublishCompany, ?string $afterUserId, int $limit): array
    {
        $db = $this->database->connection();
        $meta = $db->selectOne(
            'SELECT post_id, author_id, requires_ack FROM social.feed_post_meta WHERE post_id = ?',
            [$postId],
            false,
        );
        if ($meta === null || $meta->requires_ack !== true) {
            throw new DomainProblem(ProblemCategory::NotFound, 'feed.announcement_not_found', 'Announcement not found.');
        }
        if (!$canPublishCompany && $meta->author_id !== $actorId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'feed.access_denied', 'Announcement ack report access denied.');
        }
        $counts = $db->selectOne(<<<'SQL'
            SELECT count(*)::int AS total_targets,
                   count(*) FILTER (WHERE status = 'acknowledged')::int AS acknowledged_count,
                   count(*) FILTER (WHERE status = 'pending')::int AS pending_count,
                   count(*) FILTER (WHERE status IN ('exempt_terminated', 'exempt_transferred'))::int AS exempt_count
            FROM social.feed_announcement_targets WHERE post_id = ?
            SQL, [$postId], false);
        $cursorSql = $afterUserId === null ? '' : ' AND user_id > ?::uuid';
        $bindings = $afterUserId === null ? [$postId, $limit + 1] : [$postId, $afterUserId, $limit + 1];
        $rows = $db->select(
            "SELECT user_id, enrolled_at, reminder_count, next_reminder_at FROM social.feed_announcement_targets
             WHERE post_id = ? AND status = 'pending'{$cursorSql} ORDER BY user_id ASC LIMIT ?",
            $bindings,
            false,
        );
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = $rows[array_key_last($rows)]->user_id;
        }

        return [
            'post_id' => $postId,
            'total_targets' => (int) ($counts->total_targets ?? 0),
            'acknowledged_count' => (int) ($counts->acknowledged_count ?? 0),
            'pending_count' => (int) ($counts->pending_count ?? 0),
            'exempt_count' => (int) ($counts->exempt_count ?? 0),
            'pending_users' => array_map(static fn (object $r): array => [
                'user_id' => $r->user_id,
                'enrolled_at' => $r->enrolled_at,
                'reminder_count' => (int) $r->reminder_count,
                'next_reminder_at' => $r->next_reminder_at,
            ], $rows),
            'next_cursor' => $next,
        ];
    }
}
