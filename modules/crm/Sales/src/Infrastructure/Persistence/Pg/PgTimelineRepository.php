<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Sales\Domain\Contracts\TimelineRepository;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for monthly-partitioned `sales.timeline_entries` and `sales.activities`.
 */
final readonly class PgTimelineRepository implements TimelineRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function appendEntry(array $entry): array
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO sales.timeline_entries (
                id, company_id, entity_type, entity_id, actor_id, entry_kind,
                visibility_scope, dept_path, payload_json, occurred_at
            )
            VALUES (
                CAST(? AS uuid), CAST(? AS uuid), ?, CAST(? AS uuid), CAST(? AS uuid), ?,
                ?, CAST(? AS ext.ltree), CAST(? AS jsonb), COALESCE(CAST(? AS timestamptz), pg_catalog.clock_timestamp())
            )
            RETURNING *
            SQL,
            [
                $entry['id'],
                $entry['company_id'],
                $entry['entity_type'],
                $entry['entity_id'],
                $entry['actor_id'] ?? null,
                $entry['entry_kind'],
                (string) ($entry['visibility_scope'] ?? 'internal_team'),
                (string) ($entry['dept_path'] ?? 'root'),
                json_encode($entry['payload_json'] ?? (object) [], JSON_THROW_ON_ERROR),
                $entry['occurred_at'] ?? null,
            ],
            false,
        );

        return $row !== null ? (array) $row : $entry;
    }

    public function recordActivity(array $activity): array
    {
        $db = ($this->connection)();
        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO sales.activities (
                id, company_id, entity_type, entity_id, actor_id, activity_kind, subject, payload, due_at, created_at
            )
            VALUES (
                CAST(? AS uuid), CAST(? AS uuid), ?, CAST(? AS uuid), CAST(? AS uuid),
                ?, ?, CAST(? AS jsonb), CAST(? AS timestamptz),
                COALESCE(CAST(? AS timestamptz), pg_catalog.clock_timestamp())
            )
            RETURNING *
            SQL,
            [
                $activity['id'],
                $activity['company_id'],
                $activity['entity_type'],
                $activity['entity_id'],
                $activity['actor_id'] ?? null,
                $activity['activity_kind'],
                $activity['subject'],
                json_encode($activity['payload'] ?? (object) [], JSON_THROW_ON_ERROR),
                $activity['due_at'] ?? null,
                $activity['created_at'] ?? null,
            ],
            false,
        );

        return $row !== null ? (array) $row : $activity;
    }

    public function listTimeline(
        string $companyId,
        string $entityType,
        string $entityId,
        int $limit = 50,
        ?string $beforeOccurredAt = null,
    ): array {
        $db = ($this->connection)();
        $params = [$companyId, $entityType, $entityId];
        $beforeSql = '';
        if ($beforeOccurredAt !== null && $beforeOccurredAt !== '') {
            $beforeSql = ' AND occurred_at < CAST(? AS timestamptz)';
            $params[] = $beforeOccurredAt;
        }
        $params[] = max(1, min(200, $limit));

        $rows = $db->select(
            "SELECT * FROM sales.timeline_entries WHERE company_id = ? AND entity_type = ? AND entity_id = ?{$beforeSql} ORDER BY occurred_at DESC, id DESC LIMIT ?",
            $params,
            false,
        );

        return array_map(static fn (object $r): array => (array) $r, $rows);
    }
}
