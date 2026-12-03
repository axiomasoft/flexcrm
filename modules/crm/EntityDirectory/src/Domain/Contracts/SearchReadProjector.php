<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Contracts;

/**
 * Read port of the `entities.search_documents` projection (ADR-N12).
 *
 * The projector returns CANDIDATES only: one BitmapOr over the `tsv_public` GIN, the per-row-guarded
 * `tsv_restricted` GIN and the `trgm_text` GIN trigram index (`word_similarity >= 0.35`). Candidates are always
 * post-filtered through the EntityAuthority (anti-oracle) before leaving the module. Replica reads first execute the
 * PG 19 `WAIT FOR LSN '<lsn>' WITH (TIMEOUT '2s')` read-your-writes fence.
 *
 * @phpstan-type SearchQuery array{
 *     text: string,
 *     company_ids: list<string>,
 *     actor_id: string,
 *     active_role_id: ?string,
 *     entity_types: list<string>,
 *     limit: int,
 *     min_lsn: ?string
 * }
 * @phpstan-type SearchDocumentRecord array{
 *     entity_type: string,
 *     entity_id: string,
 *     company_id: string,
 *     title: string,
 *     score: float,
 *     matched_via: string
 * }
 * @phpstan-type SearchDocumentWrite array{
 *     entity_type: string,
 *     entity_id: string,
 *     company_id: string,
 *     title: string,
 *     public_text: string,
 *     restricted_text: string,
 *     owner_actor_id: ?string,
 *     restricted_role_ids: list<string>,
 *     fls_contour_keys: list<string>
 * }
 */
interface SearchReadProjector
{
    public const float TRIGRAM_WORD_SIMILARITY_THRESHOLD = 0.35;

    public const string REPLICA_WAIT_TIMEOUT = '2s';

    public const int MAX_LIMIT = 100;

    public const string MATCHED_TSV_PUBLIC = 'tsv_public';

    public const string MATCHED_TSV_RESTRICTED = 'tsv_restricted';

    public const string MATCHED_TRGM = 'trgm';

    /**
     * @param SearchQuery $query
     * @return list<SearchDocumentRecord>
     */
    public function search(array $query): array;

    /**
     * @param SearchDocumentWrite $document
     */
    public function upsert(array $document): void;
}
