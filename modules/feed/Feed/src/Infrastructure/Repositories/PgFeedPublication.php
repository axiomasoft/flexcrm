<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexCrm\Modules\Feed\Application\Ports\FeedPublication;
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedPost;

final readonly class PgFeedPublication implements FeedPublication
{
    public function __construct(private FeedDatabase $database) {}

    public function add(FeedContext $access, FeedPost $post, string $driver, string $externalId, ?array $document): void
    {
        $db = $this->database->connection();
        $db->insert(<<<'SQL'
            INSERT INTO feed.feed_post_meta (post_id, company_id, surface_kind, surface_target_id, group_id,
                dept_path, kind, requires_ack, applicable_to_new_hires, ack_deadline_at, pinned_until, author_id)
            VALUES (?, ?, ?, ?, ?, ?::ext.ltree, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (post_id) DO NOTHING
            SQL, [
                $post->id, $post->company($access), $post->surface, $post->target, $post->group(), $post->departmentPath,
                $post->kind, $post->requiresAck, $post->applicableToNewHires, $post->ackDeadline?->format(DATE_ATOM),
                $post->pinnedUntil?->format(DATE_ATOM), $access->actorId(),
            ]);
        $db->insert(<<<'SQL'
            INSERT INTO feed.feed_stream_entries (post_id, company_id, surface_kind, group_id, dept_path,
                kind, requires_ack, pinned_until, author_id, title, body_plain, body_document, published_at)
            SELECT post_id, company_id, surface_kind, group_id, dept_path, kind, requires_ack,
                pinned_until, author_id, ?, ?, ?::jsonb, published_at
            FROM feed.feed_post_meta WHERE post_id = ?
            ON CONFLICT (post_id) DO NOTHING
            SQL, [$post->title, $post->body, $document === null ? null : json_encode($document, JSON_THROW_ON_ERROR), $post->id]);
        $db->insert('INSERT INTO feed.feed_backend_bindings (entity_kind, canonical_id, driver, company_id, external_id)
            VALUES (\'post\', ?, ?, ?, ?) ON CONFLICT (entity_kind, canonical_id, driver) DO NOTHING',
            [$post->id, $driver, $post->company($access), $externalId]);
    }

    public function addSubjects(FeedContext $access, FeedPost $post, array $subjects): void
    {
        if ($subjects === []) {
            return;
        }
        $db = $this->database->connection();
        $companyId = $post->company($access);
        $ordinal = 1;
        foreach ($subjects as $subject) {
            $db->insert(
                <<<'SQL'
                INSERT INTO feed.post_subjects (company_id, post_id, subject_company_id, subject_type, subject_id, ordinal)
                VALUES (?::uuid, ?::uuid, ?::uuid, ?::text, ?::uuid, ?)
                ON CONFLICT (post_id, subject_company_id, subject_type, subject_id) DO NOTHING
                SQL,
                [
                    $companyId,
                    $post->id,
                    $subject['subject_company_id'],
                    $subject['subject_type'],
                    $subject['subject_id'],
                    $ordinal,
                ],
            );
            $ordinal++;
        }
    }

    public function enrollTargets(string $postId): void
    {
        $this->database->connection()->insert(<<<'SQL'
            INSERT INTO feed.feed_announcement_targets
                (post_id, company_id, user_id, applicable_to_new_hires, next_reminder_at)
            SELECT p.post_id, p.company_id, a.user_id, p.applicable_to_new_hires, p.published_at + interval '24 hours'
            FROM feed.feed_post_meta p
            CROSS JOIN LATERAL feed.feed_announcement_audience_v1(p.post_id) a
            WHERE p.post_id = ? AND p.requires_ack
            ON CONFLICT (post_id, user_id) DO NOTHING
            SQL, [$postId]);
    }

    public function readMany(array $ids): array
    {
        $results = [];
        foreach ($this->database->connection()->table('feed.feed_stream_entries')
            ->select(['post_id', 'title', 'body_plain', 'kind', 'published_at'])->where('is_erased', false)
            ->whereIn('post_id', $ids)->get() as $row) {
            $results[$row->post_id] = (array) $row;
        }

        return $results;
    }
}
