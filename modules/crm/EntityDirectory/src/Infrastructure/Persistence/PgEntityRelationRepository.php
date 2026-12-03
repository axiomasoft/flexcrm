<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Sdk\Entity\EntityRef;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 adapter of `entities.entity_relations` (RLS: company-scoped InitPlan policies).
 *
 * Every statement is fully schema-qualified; the edge upsert and its `core.entity.updated.v1` outbox rows share
 * the caller's tenant transaction (no external I/O, S04/S05).
 */
final readonly class PgEntityRelationRepository implements EntityRelationRepository
{
    private const string RETURNING = <<<'SQL'
        r.id::text AS id, r.company_id::text AS company_id, r.source_type, r.source_id::text AS source_id,
        r.target_type, r.target_id::text AS target_id, r.relation_kind, r.metadata::text AS metadata,
        r.relation_state, r.created_by_actor_id::text AS created_by_actor_id,
        pg_catalog.to_char(r.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS created_at
        SQL;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
        private EntityLifecycleOutboxPublisher $events,
    ) {}

    public function link(array $edge, array $eventContext): array
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO entities.entity_relations AS r
                (company_id, source_type, source_id, target_type, target_id, relation_kind, metadata, created_by_actor_id)
             VALUES (?::uuid, ?, ?::uuid, ?, ?::uuid, ?, ?::jsonb, ?::uuid)
             ON CONFLICT ON CONSTRAINT uq_entity_relations_edge DO UPDATE
                SET relation_state = \'active\', metadata = EXCLUDED.metadata
             RETURNING '.self::RETURNING.',
                (old.id IS NULL OR old.relation_state <> \'active\' OR old.metadata IS DISTINCT FROM r.metadata) AS changed',
            [
                $edge['company_id'],
                $edge['source_type'],
                $edge['source_id'],
                $edge['target_type'],
                $edge['target_id'],
                $edge['relation_kind'],
                json_encode($edge['metadata'] === [] ? (object) [] : $edge['metadata'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $edge['created_by_actor_id'],
            ],
            false,
        );
        if (! is_object($row)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entities.relation_write_denied',
                detail: 'The relation could not be written in the active company.',
            );
        }
        $record = self::hydrate($row);
        $changed = self::bool($row->changed ?? false);
        if ($changed) {
            $this->publishBothEnds($record, 'relation_linked', $eventContext);
        }

        return ['relation' => $record, 'changed' => $changed];
    }

    public function unlink(string $companyId, string $relationId, array $eventContext): ?array
    {
        $row = $this->connection()->selectOne(
            'UPDATE entities.entity_relations AS r SET relation_state = \'archived\'
             WHERE r.company_id = ?::uuid AND r.id = ?::uuid AND r.relation_state = \'active\'
             RETURNING '.self::RETURNING,
            [$companyId, $relationId],
            false,
        );
        if (! is_object($row)) {
            return null;
        }
        $record = self::hydrate($row);
        $this->publishBothEnds($record, 'relation_unlinked', $eventContext);

        return $record;
    }

    public function listFor(string $companyId, EntityRef $anchor, string $direction, int $limit, ?string $afterId = null): array
    {
        $predicate = match ($direction) {
            self::DIRECTION_OUTGOING => '(r.source_type = ? AND r.source_id = ?::uuid)',
            self::DIRECTION_INCOMING => '(r.target_type = ? AND r.target_id = ?::uuid)',
            default => '((r.source_type = ? AND r.source_id = ?::uuid) OR (r.target_type = ? AND r.target_id = ?::uuid))',
        };
        $bindings = [$companyId, $anchor->type->value, $anchor->id->value];
        if ($direction !== self::DIRECTION_OUTGOING && $direction !== self::DIRECTION_INCOMING) {
            $bindings[] = $anchor->type->value;
            $bindings[] = $anchor->id->value;
        }
        $bindings[] = $afterId;
        $bindings[] = $afterId;
        $bindings[] = max(1, min(100, $limit));

        $rows = $this->connection()->select(
            'SELECT '.self::RETURNING.'
             FROM entities.entity_relations AS r
             WHERE r.company_id = ?::uuid AND r.relation_state = \'active\' AND '.$predicate.'
               AND (?::uuid IS NULL OR r.id > ?::uuid)
             ORDER BY r.id
             LIMIT ?',
            $bindings,
            false,
        );

        $records = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $records[] = self::hydrate($row);
            }
        }

        return $records;
    }

    /**
     * @param array{id: string, company_id: string, source_type: string, source_id: string, target_type: string, target_id: string, relation_kind: string, metadata: array<string, mixed>, relation_state: string, created_by_actor_id: string, created_at: string} $record
     * @param array{account_id: string, company_id: string, actor_id: string, active_role_id: ?string, traceparent: string, operation_id: string} $eventContext
     */
    private function publishBothEnds(array $record, string $change, array $eventContext): void
    {
        $source = EntityRef::of($record['source_type'], $record['source_id']);
        $target = EntityRef::of($record['target_type'], $record['target_id']);
        foreach ([[$source, $target], [$target, $source]] as [$end, $counterpart]) {
            $this->events->updated($end, [
                'change' => $change,
                'relation_id' => $record['id'],
                'relation_kind' => $record['relation_kind'],
                'counterpart' => ['type' => $counterpart->type->value, 'id' => $counterpart->id->value],
            ], $eventContext);
        }
    }

    /**
     * @return array{id: string, company_id: string, source_type: string, source_id: string, target_type: string, target_id: string, relation_kind: string, metadata: array<string, mixed>, relation_state: string, created_by_actor_id: string, created_at: string}
     */
    private static function hydrate(object $row): array
    {
        $metadata = json_decode((string) ($row->metadata ?? '{}'), true, 32, JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row->id,
            'company_id' => (string) $row->company_id,
            'source_type' => (string) $row->source_type,
            'source_id' => (string) $row->source_id,
            'target_type' => (string) $row->target_type,
            'target_id' => (string) $row->target_id,
            'relation_kind' => (string) $row->relation_kind,
            'metadata' => is_array($metadata) ? $metadata : [],
            'relation_state' => (string) $row->relation_state,
            'created_by_actor_id' => (string) $row->created_by_actor_id,
            'created_at' => (string) $row->created_at,
        ];
    }

    private static function bool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
