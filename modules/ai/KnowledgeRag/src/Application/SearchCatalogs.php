<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Application;

use FlexCrm\Modules\KnowledgeRag\Domain\CatalogQuery;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\{AnnQuery, CatalogMounts};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\QueryEmbedding;
use FlexCrm\Modules\McpHub\Contracts\McpCallContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class SearchCatalogs
{
    public function __construct(private CatalogMounts $mounts, private QueryEmbedding $embedding, private Snippets $snippets) {}

    public function verify(McpCallContext $context, string $code): bool
    {
        $mount = $this->mounts->active($context, $code)[0] ?? null;

        return $mount !== null && $this->mounts->verified($context, $mount, static fn (): bool => true) === true;
    }

    /** @return list<array{catalog_code: string, reference: string, classification: string, snippet?: string}> */
    public function execute(McpCallContext $context, string $query, int $topK, ?string $code = null): array
    {
        $safe = CatalogQuery::project($query, config('knowkit.catalog_vocabulary', []));
        if ($safe === '') {
            return [];
        }
        $mounts = $this->mounts->active($context, $code);
        if ($mounts === []) {
            return [];
        }
        $vector = $this->embedding->encode($context, $safe);
        $hits = [];
        foreach ($mounts as $mount) {
            $found = $this->mounts->verified($context, $mount, self::query($mount, $safe, $vector, min($topK * 4, 80))) ?? [];
            foreach ($found as $row) {
                $hit = ['catalog_code' => $mount->catalog_code, 'reference' => $row->chunk_id, 'classification' => 'CURATED_CATALOG_RO'];
                if ($mount->max_disclosure_mode === 'snippet') {
                    $text = $this->snippets->read($row, catalog: true);
                    if ($text !== null) {
                        $hit['snippet'] = $text;
                    }
                }
                $hits[$mount->catalog_code.':'.$row->chunk_id] ??= $hit;
                if (count($hits) === $topK) {
                    break 2;
                }
            }
        }

        return $context->deadline->remainingMs() > 0 ? array_values($hits) : [];
    }

    private static function query(stdClass $mount, string $safe, ?string $vector, int $limit): \Closure
    {
        return static function (ConnectionInterface $db) use ($mount, $safe, $vector, $limit): array {
            [$table, $order, $orderParams] = AnnQuery::plan($safe, $vector, binary: true);
            $params = [$mount->remote_catalog_tenant_ulid, $mount->pinned_snapshot_ulid, $mount->remote_catalog_kb_ulid];
            $filter = "v.simple_tsvector @@ plainto_tsquery('simple', ?)";
            $params[] = $safe;
            $rescore = '';
            if ($vector !== null) {
                AnnQuery::configure($db);
                $filter = 'v.space_digest = ?';
                $params[3] = (string) config('knowkit.storage.embedding_space_digest');
                $rescore = ', v.rescore_halfvec';
            }
            $sql = <<<SQL
                SELECT c.id AS chunk_id, c.tenant_id, s.id AS source_id, r.digest, r.storage_key, r.byte_length{$rescore}
                FROM knk_cat.{$table} v
                JOIN knk_cat.chunks c ON (c.tenant_id, c.id) = (v.tenant_id, v.chunk_id)
                JOIN knk_cat.documents d ON (d.tenant_id, d.id) = (c.tenant_id, c.document_id)
                JOIN knk_cat.document_revisions dr ON (dr.tenant_id, dr.id) = (d.tenant_id, d.revision_id)
                JOIN knk_cat.source_versions sv ON (sv.tenant_id, sv.id) = (dr.tenant_id, dr.source_version_id)
                JOIN knk_cat.sources s ON (s.tenant_id, s.id) = (sv.tenant_id, sv.source_id)
                JOIN knk_cat.resource_ledger r ON (r.tenant_id, r.id) = (c.tenant_id, c.canonical_payload_ref)
                    AND r.source_id = s.id AND r.state = 'accepted' AND r.digest = c.content_digest
                WHERE v.tenant_id = ? AND EXISTS (
                    SELECT 1 FROM knk_cat.snapshot_memberships sm
                    WHERE sm.snapshot_id = ? AND sm.kb_id = ?
                        AND (sm.tenant_id, sm.generation_id, sm.revision_id, sm.chunk_set_id) = (v.tenant_id, v.generation_id, dr.id, c.chunk_set_id)
                ) AND {$filter} AND s.lifecycle_state = 'active'
                AND NOT EXISTS (SELECT 1 FROM knk_cat.tombstones ts WHERE (ts.tenant_id, ts.source_id) = (s.tenant_id, s.id))
                ORDER BY {$order} LIMIT ?
                SQL;
            $params = [...$params, ...$orderParams, $vector === null ? $limit : 100];
            if ($vector !== null) {
                $sql = "WITH shortlist AS MATERIALIZED ({$sql}) SELECT * FROM shortlist
                    ORDER BY rescore_halfvec OPERATOR(ext.<=>) ?::ext.halfvec(1024), chunk_id LIMIT ?";
                $params = [...$params, $vector, $limit];
            }

            return $db->select($sql, $params, false);
        };
    }
}
