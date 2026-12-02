<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Feed\Application\Ports\ActivityStream;
use FlexCrm\Modules\Feed\Domain\FeedCursor;

final readonly class PgActivityStream implements ActivityStream
{
    public function __construct(private FeedDatabase $database) {}

    public function candidates(?string $cursor, int $limit): array
    {
        $query = $this->database->connection()->table('social.activity_stream_entries')
            ->select(['id', 'occurred_at', 'company_id', 'source_domain', 'entity_type', 'entity_id', 'summary_json'])
            ->whereNull('revoked_at')->orderByDesc('occurred_at')->orderByDesc('id')->limit($limit);
        if ($cursor !== null) {
            $after = FeedCursor::decode($cursor);
            $query->whereRaw('(occurred_at, id) < (?::timestamptz, ?::uuid)', [$after->timestamp, $after->id]);
        }

        return $query->get()->map(static function (object $row): array {
            $summary = json_decode($row->summary_json, true, flags: JSON_THROW_ON_ERROR);
            $item = (array) $row;
            unset($item['summary_json']);

            return $item + ['summary' => ['event_type' => $summary['event_type'] ?? null]];
        })->all();
    }

    public function record(string $eventId, DateTimeImmutable $at, string $companyId, string $domain, string $entityType,
        string $entityId, string $eventType): void
    {
        $this->database->connection()->insert(<<<'SQL'
            INSERT INTO social.activity_stream_entries
                (occurred_at, company_id, source_domain, source_event_id, entity_type, entity_id, visibility_scope, summary_json)
            VALUES (?, ?, ?, ?, ?, ?, 'company', jsonb_build_object('event_type', ?::text))
            ON CONFLICT (occurred_at, source_event_id, visibility_scope, recipient_user_id) DO NOTHING
            SQL, [$at->format('Y-m-d H:i:s.uP'), $companyId, $domain, $eventId, $entityType, $entityId, $eventType]);
    }
}
