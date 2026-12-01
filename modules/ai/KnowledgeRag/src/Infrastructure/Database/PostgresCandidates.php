<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Database;

use FlexCrm\Modules\KnowledgeRag\Application\Candidates;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\QueryEmbedding;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PostgresCandidates implements Candidates
{
    private const string FIELDS = <<<'SQL'
        c.id AS chunk_id, c.tenant_id, s.id AS source_id, b.id AS binding_id, b.source_system,
        b.source_entity_type, b.source_entity_id, b.acl_epoch, b.taint_level, b.taint_flags,
        r.storage_key, r.digest, r.byte_length
        SQL;

    private const string JOINS = <<<'SQL'
        JOIN ai_knk.documents d ON (d.tenant_id, d.id) = (c.tenant_id, c.document_id)
        JOIN ai_knk.document_revisions dr ON (dr.tenant_id, dr.id) = (d.tenant_id, d.revision_id)
        JOIN ai_knk.source_versions sv ON (sv.tenant_id, sv.id) = (dr.tenant_id, dr.source_version_id)
        JOIN ai_knk.sources s ON (s.tenant_id, s.id) = (sv.tenant_id, sv.source_id)
        JOIN ai.ai_rag_source_bindings b ON b.knowkit_revision_id = dr.id AND b.knowkit_source_id = s.id
        JOIN ai_knk.resource_ledger r ON (r.tenant_id, r.id) = (c.tenant_id, c.canonical_payload_ref)
            AND r.source_id = s.id AND r.state = 'accepted' AND r.digest = c.content_digest
        JOIN ai_knk.tenants t ON t.id = c.tenant_id AND t.serving_state = 'ready'
        SQL;

    private const string LIVE = <<<'SQL'
        NOT b.is_tombstoned AND s.lifecycle_state = 'active'
        AND NOT EXISTS (SELECT 1 FROM ai_knk.tombstones ts WHERE (ts.tenant_id, ts.source_id) = (s.tenant_id, s.id))
        AND NOT EXISTS (
            SELECT 1 FROM ai_knk.source_version_state vs
            WHERE (vs.tenant_id, vs.id) = (sv.tenant_id, sv.id) AND vs.usability <> 'usable'
        )
        AND b.acl_principals && ARRAY[?::text, ?::text, ?::text]
        SQL;

    public function __construct(private RagDatabase $database, private QueryEmbedding $embedding) {}

    public function search(McpCallContext $context, string $query, int $limit, ?string $folder = null): array
    {
        $vector = $this->embedding->encode($context, $query);

        return $this->database->run($context, function (ConnectionInterface $db) use ($context, $query, $vector, $limit, $folder): array {
            $binary = $vector !== null && $db->scalar('SELECT count(*) > 500000 FROM (SELECT 1 FROM ai_knk.chunks LIMIT 500001) AS size', [], false) === true;
            [$table, $order, $orderParams] = AnnQuery::plan($query, $vector, $binary);
            $live = self::LIVE;
            $fields = self::FIELDS;
            $joins = self::JOINS;
            $params = self::principals($context);
            $filter = '';
            if ($folder !== null) {
                $filter .= ' AND b.folder_ltree OPERATOR(ext.<@) ?::ext.ltree';
                $params[] = $folder;
            }
            if ($vector === null) {
                $filter .= " AND v.simple_tsvector @@ plainto_tsquery('simple', ?)";
                $params[] = $query;
            } else {
                AnnQuery::configure($db);
                $filter .= ' AND v.space_digest = ?';
                $params[] = (string) config('knowkit.storage.embedding_space_digest');
            }
            $rescore = $binary ? ', v.rescore_halfvec' : '';
            $sql = <<<SQL
                SELECT {$fields}{$rescore} FROM ai_knk.{$table} v
                JOIN ai_knk.chunks c ON (c.tenant_id, c.id) = (v.tenant_id, v.chunk_id)
                {$joins}
                WHERE {$live}{$filter}
                AND EXISTS (
                    SELECT 1 FROM ai_knk.snapshot_memberships sm
                    JOIN ai_knk.knowledge_bases kb ON (kb.tenant_id, kb.id, kb.active_snapshot_id) = (sm.tenant_id, sm.kb_id, sm.snapshot_id)
                    JOIN ai_knk.publication_snapshots p ON (p.tenant_id, p.id) = (sm.tenant_id, sm.snapshot_id)
                    WHERE (sm.tenant_id, sm.generation_id, sm.revision_id, sm.chunk_set_id) = (v.tenant_id, v.generation_id, dr.id, c.chunk_set_id)
                        AND p.sealed AND kb.removed_at IS NULL
                )
                ORDER BY {$order} LIMIT ?
                SQL;
            $params = [...$params, ...$orderParams, $binary ? 100 : $limit];
            if ($binary) {
                $sql = "WITH shortlist AS MATERIALIZED ({$sql}) SELECT * FROM shortlist
                    ORDER BY rescore_halfvec OPERATOR(ext.<=>) ?::ext.halfvec(1024), chunk_id LIMIT ?";
                $params = [...$params, $vector, $limit];
            }

            $unique = [];
            foreach ($db->select($sql, $params, false) as $row) {
                $unique[$row->chunk_id] ??= $row;
            }

            return array_values($unique);
        });
    }

    public function current(McpCallContext $context, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $fields = self::FIELDS;
        $joins = self::JOINS;
        $live = self::LIVE;

        return $this->database->run($context, static fn (ConnectionInterface $db): array => $db->select(
            "SELECT {$fields} FROM ai_knk.chunks c {$joins} WHERE {$live}
                AND c.id = ANY(ARRAY(SELECT jsonb_array_elements_text(?::jsonb))::char(26)[])
                AND EXISTS (
                    SELECT 1 FROM ai_knk.snapshot_memberships sm
                    JOIN ai_knk.knowledge_bases kb ON (kb.tenant_id, kb.id, kb.active_snapshot_id) = (sm.tenant_id, sm.kb_id, sm.snapshot_id)
                    JOIN ai_knk.publication_snapshots p ON (p.tenant_id, p.id) = (sm.tenant_id, sm.snapshot_id)
                    WHERE (sm.tenant_id, sm.revision_id, sm.chunk_set_id) = (c.tenant_id, dr.id, c.chunk_set_id)
                        AND p.sealed AND kb.removed_at IS NULL
                )",
            [...self::principals($context), json_encode($ids, JSON_THROW_ON_ERROR)], false,
        ));
    }

    public function invalidate(McpCallContext $context, string $sourceId, int $epoch): void
    {
        $watermark = max(1, $epoch);
        $hash = hash('sha256', $sourceId.':'.$watermark);
        $this->database->run($context, static fn (ConnectionInterface $db): bool => $db->statement(
            'INSERT INTO ai_agt.source_invalidation_receipts (tenant_id, id, payload_hash, source_ref, watermark)
             VALUES (?, ?, ?, ?, ?) ON CONFLICT (tenant_id, id) DO NOTHING',
            [$context->principal->identity->companyId, 'rag:'.$hash, $hash, $sourceId, $watermark],
        ));
    }

    /** @return list<string> */
    private static function principals(McpCallContext $context): array
    {
        $id = $context->principal->identity;

        return ['company:'.$id->companyId, 'actor:'.$id->actorId, 'role:'.$id->activeRoleId];
    }
}
