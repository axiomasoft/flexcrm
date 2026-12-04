<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use PDO;

/**
 * Persistent `halfvec(1024)` HNSW repository (`ai_knk.knk_chunks` + `ai.ai_rag_source_bindings`)
 * executing SQL pre-filtering by `company_id` + `coarse_partition_key` (top-40) under the
 * 4 mandatory `SET LOCAL hnsw.*` search transaction parameters (`S08`/`S18`).
 */
final readonly class HalfvecHnswSearchRepository
{
    public const int EMBEDDING_DIMENSIONS = 1024;
    public const int PREFILTER_TOP_K = 40;

    /** @var list<string> */
    public const array HNSW_SET_LOCAL_STATEMENTS = [
        "SET LOCAL hnsw.iterative_scan = 'relaxed_order'",
        'SET LOCAL hnsw.ef_search = 100',
        'SET LOCAL hnsw.max_scan_tuples = 20000',
        'SET LOCAL hnsw.scan_mem_multiplier = 2',
    ];

    /**
     * @param Closure(Closure(list<string>): list<array<string, mixed>>): list<array<string, mixed>> $readTransactionRunner
     *        Executes the read-only search transaction, applying the 4 `SET LOCAL hnsw.*` statements before querying.
     * @param Closure(string, array<string, mixed>): list<array<string, mixed>> $queryExecutor
     *        Executes the parameterized `halfvec(1024)` SQL query inside the active read transaction.
     * @param Closure(string, string, list<string>): list<array<string, mixed>> $currentBindingsLoader
     *        Loads fresh chunk + binding rows by `(accountId, companyId, chunkIds)` for live re-verification.
     */
    public function __construct(
        private Closure $readTransactionRunner,
        private Closure $queryExecutor,
        private Closure $currentBindingsLoader,
    ) {}

    /**
     * Builds a PDO-backed fail-closed instance verifying real PG 19 `halfvec(1024)` HNSW execution.
     */
    #[\NoDiscard]
    public static function fromPdo(PDO $pdo): self
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $readTx = static function (Closure $work) use ($pdo): array {
            $started = false;
            if (! $pdo->inTransaction()) {
                $pdo->beginTransaction();
                $started = true;
            }
            try {
                foreach (self::HNSW_SET_LOCAL_STATEMENTS as $stmt) {
                    $pdo->exec($stmt);
                }

                /** @var list<array<string, mixed>> $result */
                $result = $work(self::HNSW_SET_LOCAL_STATEMENTS);
                if ($started) {
                    $pdo->commit();
                }

                return $result;
            } catch (\Throwable $e) {
                if ($started && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        };

        $queryExec = static function (string $sql, array $params) use ($pdo): array {
            $stmt = $pdo->prepare($sql);
            foreach ($params as $key => $value) {
                if ($value === null && ! str_contains($sql, ':'.$key)) {
                    continue;
                }
                $type = is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR;
                $stmt->bindValue(':'.$key, $value, $type);
            }
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return $rows;
        };

        $bindingsLoader = static function (string $accountId, string $companyId, array $chunkIds) use ($pdo): array {
            if ($chunkIds === []) {
                return [];
            }

            $placeholders = implode(', ', array_fill(0, count($chunkIds), '?'));
            $sql = <<<SQL
                SELECT
                    c.id AS chunk_id,
                    c.document_id,
                    c.company_id,
                    c.coarse_partition_key,
                    c.content_text,
                    b.id AS binding_id,
                    b.knowkit_source_id,
                    b.source_system,
                    b.source_entity_type,
                    b.source_entity_id,
                    b.acl_epoch,
                    b.taint_level,
                    b.taint_flags,
                    b.is_tombstoned
                FROM ai_knk.knk_chunks c
                JOIN ai_knk.knk_documents d ON d.id = c.document_id AND d.company_id = c.company_id
                JOIN ai.ai_rag_source_bindings b ON b.company_id = d.company_id AND b.knowkit_source_id = d.knowkit_source_id
                WHERE c.account_id = ?
                  AND c.company_id = ?
                  AND NOT b.is_tombstoned
                  AND d.status = 'indexed'
                  AND c.id IN ({$placeholders})
                SQL;

            $stmt = $pdo->prepare($sql);
            $stmt->execute([$accountId, $companyId, ...$chunkIds]);

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return $rows;
        };

        return new self($readTx, $queryExec, $bindingsLoader);
    }

    /**
     * Validates and formats a 1024-dimensional embedding vector into PostgreSQL `ext.halfvec(1024)` literal syntax.
     *
     * @param list<float|int> $embedding
     */
    #[\NoDiscard]
    public static function formatHalfvecLiteral(array $embedding): string
    {
        if (count($embedding) !== self::EMBEDDING_DIMENSIONS) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_embedding_dimension',
                detail: sprintf(
                    'KnowKit embeddings must have exactly %d dimensions for halfvec(1024); got %d.',
                    self::EMBEDDING_DIMENSIONS,
                    count($embedding),
                ),
                httpStatusOverride: 422,
            );
        }

        $parts = [];
        foreach ($embedding as $value) {
            $float = (float) $value;
            if (! is_finite($float)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'knowledge.invalid_embedding_value',
                    detail: 'Embedding vector must contain only finite numeric coordinates.',
                    httpStatusOverride: 422,
                );
            }
            $parts[] = (string) $float;
        }

        return '['.implode(',', $parts).']';
    }

    /**
     * Canonical SQL using `ext.halfvec(1024)` + `ext.<=>` cosine distance and `company_id` + `coarse_partition_key` pre-filter.
     */
    #[\NoDiscard]
    public static function buildSearchSql(bool $withFolderFilter = false): string
    {
        $folderClause = $withFolderFilter ? ' AND b.folder_ltree OPERATOR(ext.<@) :folder_ltree::ext.ltree' : '';

        return <<<SQL
            SELECT
                c.id AS chunk_id,
                c.document_id,
                c.company_id,
                c.coarse_partition_key,
                c.content_text,
                b.id AS binding_id,
                b.knowkit_source_id,
                b.source_system,
                b.source_entity_type,
                b.source_entity_id,
                b.acl_epoch,
                b.taint_level,
                b.taint_flags,
                (c.embedding OPERATOR(ext.<=>) :query_halfvec::ext.halfvec(1024)) AS cosine_distance
            FROM ai_knk.knk_chunks c
            JOIN ai_knk.knk_documents d
              ON d.id = c.document_id
             AND d.company_id = c.company_id
            JOIN ai.ai_rag_source_bindings b
              ON b.company_id = d.company_id
             AND b.knowkit_source_id = d.knowkit_source_id
            WHERE c.account_id = :account_id
              AND c.company_id = :company_id
              AND c.coarse_partition_key = :coarse_partition_key
              AND d.status = 'indexed'
              AND NOT b.is_tombstoned{$folderClause}
            ORDER BY c.embedding OPERATOR(ext.<=>) :query_halfvec::ext.halfvec(1024) ASC
            LIMIT :top_limit
            SQL;
    }

    /**
     * Executes SQL pre-filtered `halfvec(1024)` HNSW search (capped at top-40 candidates).
     *
     * @param list<float|int> $embedding
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function searchTopCandidates(
        string $accountId,
        string $companyId,
        string $coarsePartitionKey,
        array $embedding,
        int $limit = self::PREFILTER_TOP_K,
        ?string $folderLtree = null,
    ): array {
        $partition = trim($coarsePartitionKey, " \n\r\t\v");
        if ($partition === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'knowledge.invalid_partition_key',
                detail: 'coarse_partition_key must be a non-empty partition identifier.',
                httpStatusOverride: 422,
            );
        }

        $cappedLimit = max(1, min(self::PREFILTER_TOP_K, $limit));
        $halfvecLiteral = self::formatHalfvecLiteral($embedding);
        $hasFolder = $folderLtree !== null && $folderLtree !== '';
        $sql = self::buildSearchSql($hasFolder);
        $params = [
            'account_id' => $accountId,
            'company_id' => $companyId,
            'coarse_partition_key' => $partition,
            'query_halfvec' => $halfvecLiteral,
            'top_limit' => $cappedLimit,
        ];
        if ($hasFolder) {
            $params['folder_ltree'] = $folderLtree;
        }

        return ($this->readTransactionRunner)(
            /** @param list<string> $appliedSettings */
            function (array $appliedSettings) use ($sql, $params): array {
                foreach (self::HNSW_SET_LOCAL_STATEMENTS as $required) {
                    if (! in_array($required, $appliedSettings, true)) {
                        throw new DomainProblem(
                            category: ProblemCategory::Unavailable,
                            errorCode: 'knowledge.hnsw_settings_missing',
                            detail: sprintf('Missing required HNSW transaction parameter: %s', $required),
                            httpStatusOverride: 503,
                        );
                    }
                }

                return ($this->queryExecutor)($sql, $params);
            },
        );
    }

    /**
     * Loads fresh chunk + binding rows for live ACL re-check at evidence disclosure time.
     *
     * @param list<string> $chunkIds
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function fetchCurrentBindings(string $accountId, string $companyId, array $chunkIds): array
    {
        if ($chunkIds === []) {
            return [];
        }

        return ($this->currentBindingsLoader)($accountId, $companyId, array_values(array_unique($chunkIds)));
    }
}
