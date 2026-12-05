<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Contracts\FeedContext;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQuery;
use FlexCrm\Modules\Feed\Domain\FeedCursor;

final readonly class PgFeedStream implements FeedStreamQuery
{
    private const string COLUMNS = 'e.post_id, e.company_id, e.kind, e.title, e.body_plain, e.published_at, e.requires_ack, e.pinned_until';
    private const string STICKIES = <<<'SQL'
        WITH mandatory AS MATERIALIZED (
            SELECT e.post_id, e.published_at
            FROM feed.feed_stream_entries e
            JOIN feed.feed_announcement_targets t ON t.post_id = e.post_id
                AND t.company_id IS NOT DISTINCT FROM e.company_id
            WHERE e.requires_ack AND NOT e.is_erased AND t.status = 'pending' AND t.user_id = ?
            ORDER BY e.published_at DESC, e.post_id DESC LIMIT 20
        ), pinned AS MATERIALIZED (
            SELECT e.post_id, e.published_at
            FROM feed.feed_stream_entries e
            WHERE NOT e.is_erased AND e.pinned_until > statement_timestamp()
              AND NOT EXISTS (SELECT 1 FROM mandatory m WHERE m.post_id = e.post_id)
            ORDER BY e.pinned_until DESC, e.published_at DESC, e.post_id DESC LIMIT 10
        )
        SQL;

    public function __construct(private FeedDatabase $database) {}

    public function page(FeedContext $access, ?string $cursor, int $limit): array
    {
        $after = $cursor === null ? null : FeedCursor::decode($cursor);
        $limit = min(max($limit, 1), 100);
        $db = $this->database->connection();
        $cursorFilter = '';
        $cursorBindings = [];
        if ($after !== null) {
            $cursorFilter = 'AND (e.published_at, e.post_id) < (?::timestamptz, ?::uuid)';
            $cursorBindings = [$after->timestamp, $after->id];
        }
        // company_id equality uses feed_stream_chronology. ANY(visible) seq-scans the table.
        $pageLimit = $limit + 1;
        $bindings = array_merge([$access->actorId()], $cursorBindings, [$pageLimit], $cursorBindings, [$pageLimit, $pageLimit]);
        $where = 'NOT e.is_erased AND NOT EXISTS (SELECT 1 FROM mandatory m WHERE m.post_id = e.post_id)
                    AND NOT EXISTS (SELECT 1 FROM pinned p WHERE p.post_id = e.post_id) '.$cursorFilter;
        $sticky = $after === null ? "
            UNION ALL SELECT 'sticky_mandatory_ack', ".self::COLUMNS." FROM mandatory m
                JOIN feed.feed_stream_entries e ON e.post_id = m.post_id
            UNION ALL SELECT 'sticky_pinned', ".self::COLUMNS." FROM pinned p
                JOIN feed.feed_stream_entries e ON e.post_id = p.post_id" : '';
        $rows = $db->select(self::STICKIES.", page_items AS (
                SELECT post_id, company_id, kind, title, body_plain, published_at, requires_ack, pinned_until FROM (
                    SELECT ".self::COLUMNS."
                    FROM (
                        SELECT DISTINCT company_id
                        FROM unnest(COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]) AS raw(company_id)
                    ) AS scope
                    JOIN LATERAL (
                        SELECT ".self::COLUMNS." FROM feed.feed_stream_entries e
                        WHERE e.company_id = scope.company_id AND {$where}
                        ORDER BY e.published_at DESC, e.post_id DESC LIMIT ?
                    ) e ON true
                    UNION ALL (
                        SELECT ".self::COLUMNS." FROM feed.feed_stream_entries e
                        WHERE pg_catalog.current_setting('flexcrm.company_mode', true) = 'holding_all'
                          AND e.company_id IS NULL AND {$where}
                        ORDER BY e.published_at DESC, e.post_id DESC LIMIT ?
                    )
                ) merged
                ORDER BY published_at DESC, post_id DESC LIMIT ?
            )
            SELECT * FROM (SELECT 'items' AS section, w.* FROM page_items w
                {$sticky}) sections
            ORDER BY section, CASE WHEN section = 'sticky_pinned' THEN pinned_until END DESC, published_at DESC, post_id DESC",
            $bindings, false);
        $result = ['sticky_mandatory_ack' => [], 'sticky_pinned' => [], 'items' => [], 'next_cursor' => null];
        foreach ($rows as $row) {
            $section = $row->section;
            unset($row->section);
            $result[$section][] = (array) $row;
        }
        if (count($result['items']) > $limit) {
            array_pop($result['items']);
            $last = $result['items'][array_key_last($result['items'])];
            $result['next_cursor'] = FeedCursor::encode($last['published_at'], $last['post_id']);
        }

        return $result;
    }

    public function search(FeedContext $access, string $query, int $limit): array
    {
        if (trim($query) === '' || strlen($query) > 500) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_query', 'Feed search query is invalid.');
        }
        $rows = $this->database->connection()->select(<<<'SQL'
            WITH matches AS MATERIALIZED (
                SELECT post_id, rank FROM feed.search_feed_ids_v1(?, ?)
            )
            SELECT e.post_id, e.company_id, e.title, e.kind, e.published_at, m.rank::text AS rank,
                ts_headline('russian', left(coalesce(e.body_plain, ''), 65536), websearch_to_tsquery('russian', ?),
                    'StartSel=[[, StopSel=]], MaxFragments=2, MaxWords=16, MinWords=5') AS headline
            FROM matches m JOIN feed.feed_stream_entries e ON e.post_id = m.post_id
            WHERE NOT e.is_erased ORDER BY m.rank DESC, e.published_at DESC, e.post_id DESC
            SQL, [$query, $limit, $query], false);

        return array_map(static fn (object $row): array => (array) $row, $rows);
    }

    public function find(FeedContext $access, string $postId): ?array
    {
        $row = $this->database->connection()->selectOne(<<<'SQL'
            SELECT post_id, company_id, group_id, kind, title, body_plain, author_id, published_at, requires_ack
            FROM feed.feed_stream_entries
            WHERE post_id = ? AND NOT is_erased
            LIMIT 1
            SQL, [$postId], false);

        return $row === null ? null : (array) $row;
    }

    public function batchMeta(FeedContext $access, array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        $rows = $this->database->connection()->table('feed.feed_stream_entries')
            ->select(['post_id', 'kind', 'title', 'body_plain', 'published_at'])
            ->where('is_erased', false)
            ->whereIn('post_id', $postIds)
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->post_id] = (array) $row;
        }

        return $result;
    }
}
