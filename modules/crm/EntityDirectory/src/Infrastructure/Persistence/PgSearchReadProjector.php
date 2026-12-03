<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\SearchReadProjector;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * PostgreSQL 19 search projector over `entities.search_documents`.
 *
 * - One prepared, fully schema-qualified statement whose WHERE clause is a BitmapOr of three GIN index scans:
 *   `tsv_public @@ q`, per-row guarded `tsv_restricted @@ q` (owner or `acl_guard.restricted_role_ids` contains the
 *   active role) and the trigram `raw <% trgm_text` with `pg_trgm.word_similarity_threshold = 0.35`
 *   (transaction-local `set_config`).
 * - The statement runs as the runtime role, so the company InitPlan RLS policies apply in addition to the explicit
 *   `company_id = ANY(visible companies)` predicate (defence in depth; no SECURITY DEFINER bypass of FORCE RLS).
 * - Replica reads with a read-your-writes token first execute PG 19 `WAIT FOR LSN '<lsn>' WITH (TIMEOUT '2s')`.
 */
final readonly class PgSearchReadProjector implements SearchReadProjector
{
    public const string SEARCH_SQL = <<<'SQL'
        WITH p AS (
            SELECT pg_catalog.websearch_to_tsquery('pg_catalog.simple'::regconfig, ?) AS q,
                   pg_catalog.lower(?) AS raw,
                   ?::uuid AS actor_id,
                   ?::text AS role_id,
                   ?::uuid[] AS company_ids,
                   ?::text[] AS entity_types
        )
        SELECT d.entity_type,
               d.entity_id::text AS entity_id,
               d.company_id::text AS company_id,
               d.title,
               GREATEST(
                   pg_catalog.ts_rank_cd(d.tsv_public, p.q),
                   CASE WHEN d.owner_actor_id = p.actor_id
                             OR pg_catalog.jsonb_exists(d.acl_guard -> 'restricted_role_ids', p.role_id)
                        THEN pg_catalog.ts_rank_cd(d.tsv_restricted, p.q) ELSE 0 END,
                   ext.word_similarity(p.raw, d.trgm_text)
               )::double precision AS score,
               CASE
                   WHEN d.tsv_public @@ p.q THEN 'tsv_public'
                   WHEN (d.owner_actor_id = p.actor_id
                         OR pg_catalog.jsonb_exists(d.acl_guard -> 'restricted_role_ids', p.role_id))
                        AND d.tsv_restricted @@ p.q THEN 'tsv_restricted'
                   ELSE 'trgm'
               END AS matched_via
        FROM entities.search_documents AS d
        CROSS JOIN p
        WHERE d.company_id = ANY (p.company_ids)
          AND (pg_catalog.cardinality(p.entity_types) = 0 OR d.entity_type = ANY (p.entity_types))
          AND (
                d.tsv_public @@ p.q
             OR ((d.owner_actor_id = p.actor_id
                  OR pg_catalog.jsonb_exists(d.acl_guard -> 'restricted_role_ids', p.role_id))
                 AND d.tsv_restricted @@ p.q)
             OR p.raw OPERATOR(ext.<%) d.trgm_text
          )
        ORDER BY score DESC, d.entity_type, d.entity_id
        LIMIT ?
        SQL;

    public const string UPSERT_SQL = <<<'SQL'
        INSERT INTO entities.search_documents AS d
            (entity_type, entity_id, company_id, title, tsv_public, tsv_restricted, trgm_text, acl_guard,
             owner_actor_id, fls_contour_keys, updated_at)
        VALUES (
            ?, ?::uuid, ?::uuid, ?,
            pg_catalog.setweight(pg_catalog.to_tsvector('pg_catalog.simple'::regconfig, ?), 'A')
                || pg_catalog.to_tsvector('pg_catalog.simple'::regconfig, ?),
            pg_catalog.to_tsvector('pg_catalog.simple'::regconfig, ?),
            pg_catalog.lower(?),
            ?::jsonb, ?::uuid, ?::text[], pg_catalog.clock_timestamp()
        )
        ON CONFLICT (entity_type, entity_id) DO UPDATE SET
            company_id = EXCLUDED.company_id,
            title = EXCLUDED.title,
            tsv_public = EXCLUDED.tsv_public,
            tsv_restricted = EXCLUDED.tsv_restricted,
            trgm_text = EXCLUDED.trgm_text,
            acl_guard = EXCLUDED.acl_guard,
            owner_actor_id = EXCLUDED.owner_actor_id,
            fls_contour_keys = EXCLUDED.fls_contour_keys,
            updated_at = EXCLUDED.updated_at
        SQL;

    private const string LSN_PATTERN = '/^[0-9A-Fa-f]{1,8}\/[0-9A-Fa-f]{1,8}$/D';

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const string TYPE_PATTERN = '/^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$/D';

    private const string CONTOUR_PATTERN = '/^[a-z][a-z0-9_.:]{0,127}$/D';

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $db
     * @param ConnectionInterface|(Closure(): ?ConnectionInterface)|null $readDb
     * @param (Closure(): ?ScopeContext)|null $scopeResolver
     */
    public function __construct(
        private ConnectionInterface|Closure $db,
        private ConnectionInterface|Closure|null $readDb = null,
        private ?Closure $scopeResolver = null,
    ) {}

    public function search(array $query): array
    {
        $companies = self::uuidArray($query['company_ids']);
        if ($query['company_ids'] === []) {
            return [];
        }
        foreach ($query['entity_types'] as $type) {
            if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
                throw self::invalid('Search entity type filter entries must be <domain>.<entity> keys.');
            }
        }
        if (preg_match(self::UUID_PATTERN, $query['actor_id']) !== 1
            || ($query['active_role_id'] !== null && preg_match(self::UUID_PATTERN, $query['active_role_id']) !== 1)) {
            throw self::invalid('Search actor and role must be canonical UUIDs.');
        }
        $limit = max(1, min(self::MAX_LIMIT, $query['limit']));

        $db = $this->readConnection();
        if ($query['min_lsn'] !== null) {
            $this->waitForReplayedLsn($db, $query['min_lsn']);
        }

        $run = static function (ConnectionInterface $txDb) use ($query, $companies, $limit): array {
            $txDb->selectOne(
                "SELECT pg_catalog.set_config('pg_trgm.word_similarity_threshold', ?, true) AS threshold",
                [sprintf('%.2F', self::TRIGRAM_WORD_SIMILARITY_THRESHOLD)],
                false,
            );

            return $txDb->select(self::SEARCH_SQL, [
                $query['text'],
                $query['text'],
                $query['actor_id'],
                $query['active_role_id'] ?? '',
                $companies,
                '{'.implode(',', $query['entity_types']).'}',
                $limit,
            ], false);
        };
        $scopeCtx = $this->scopeResolver !== null ? ($this->scopeResolver)() : null;
        if ($db->transactionLevel() > 0) {
            $rows = $run($db);
        } elseif ($scopeCtx instanceof ScopeContext) {
            $rows = TenantSqlTransaction::readOnly($db, $scopeCtx, $run);
        } else {
            // `set_config(..., true)` is transaction-local: open a transaction when the caller has none.
            $rows = $db->transaction($run);
        }

        $records = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $records[] = [
                'entity_type' => (string) $row->entity_type,
                'entity_id' => (string) $row->entity_id,
                'company_id' => (string) $row->company_id,
                'title' => (string) $row->title,
                'score' => (float) $row->score,
                'matched_via' => (string) $row->matched_via,
            ];
        }

        return $records;
    }

    public function upsert(array $document): void
    {
        if (preg_match(self::TYPE_PATTERN, $document['entity_type']) !== 1
            || preg_match(self::UUID_PATTERN, $document['entity_id']) !== 1
            || preg_match(self::UUID_PATTERN, $document['company_id']) !== 1
            || ($document['owner_actor_id'] !== null && preg_match(self::UUID_PATTERN, $document['owner_actor_id']) !== 1)) {
            throw self::invalid('Search document identifiers must be canonical.');
        }
        foreach ($document['restricted_role_ids'] as $roleId) {
            if (preg_match(self::UUID_PATTERN, $roleId) !== 1) {
                throw self::invalid('restricted_role_ids entries must be canonical UUIDs.');
            }
        }
        foreach ($document['fls_contour_keys'] as $contour) {
            if (preg_match(self::CONTOUR_PATTERN, $contour) !== 1) {
                throw self::invalid('fls_contour_keys entries must be lowercase contour keys.');
            }
        }

        $this->connection()->statement(self::UPSERT_SQL, [
            $document['entity_type'],
            $document['entity_id'],
            $document['company_id'],
            $document['title'],
            $document['title'],
            $document['public_text'],
            $document['restricted_text'],
            $document['title'].' '.$document['public_text'],
            json_encode(['restricted_role_ids' => array_values($document['restricted_role_ids'])], JSON_THROW_ON_ERROR),
            $document['owner_actor_id'],
            '{'.implode(',', $document['fls_contour_keys']).'}',
        ]);
    }

    /**
     * PG 19 read-your-writes fence on hot standbys; a no-op on the primary.
     */
    private function waitForReplayedLsn(ConnectionInterface $db, string $lsn): void
    {
        if (preg_match(self::LSN_PATTERN, $lsn) !== 1) {
            throw self::invalid('min_lsn must be a PostgreSQL LSN (X/Y hex).');
        }
        // Check recovery on the same primary/dedicated-replica PDO that runs WAIT FOR LSN and the search tx.
        $recovery = $db->selectOne('SELECT pg_catalog.pg_is_in_recovery() AS replica', [], false);
        if (! is_object($recovery) || ! in_array($recovery->replica ?? false, [true, 1, '1', 't', 'true'], true)) {
            return;
        }
        if ($db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entities.replica_lag',
                detail: 'WAIT FOR LSN must execute before opening a read transaction snapshot.',
                retryable: true,
                retryAfterSeconds: 1,
            );
        }
        try {
            // Utility statement: the validated LSN literal is inlined (no bind parameters for WAIT FOR).
            $db->statement(sprintf("WAIT FOR LSN '%s' WITH (TIMEOUT '%s')", strtoupper($lsn), self::REPLICA_WAIT_TIMEOUT));
        } catch (Throwable $error) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'entities.replica_lag',
                detail: sprintf('The search replica did not replay the requested LSN within %s.', self::REPLICA_WAIT_TIMEOUT),
                retryable: true,
                retryAfterSeconds: 1,
                previous: $error,
            );
        }
    }

    /**
     * @param list<string> $ids
     */
    private static function uuidArray(array $ids): string
    {
        foreach ($ids as $id) {
            if (preg_match(self::UUID_PATTERN, $id) !== 1) {
                throw self::invalid('Search company scope must contain canonical UUIDs.');
            }
        }

        return '{'.implode(',', $ids).'}';
    }

    private static function invalid(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'entities.validation_failed',
            detail: $detail,
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }

    private function readConnection(): ConnectionInterface
    {
        if ($this->readDb === null) {
            return $this->connection();
        }
        $read = $this->readDb instanceof Closure ? ($this->readDb)() : $this->readDb;

        return $read ?? $this->connection();
    }
}
