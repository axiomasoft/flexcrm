<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Infrastructure\Database;

use Illuminate\Database\ConnectionInterface;

final class AnnQuery
{
    public const string SETTINGS = <<<'SQL'
        SET LOCAL hnsw.iterative_scan = 'relaxed_order';
        SET LOCAL hnsw.max_scan_tuples = 20000;
        SET LOCAL hnsw.scan_mem_multiplier = 2;
        SQL;

    public static function configure(ConnectionInterface $db): void
    {
        $db->unprepared(self::SETTINGS);
    }

    /** @return array{string, string, list<string>} */
    public static function plan(string $query, ?string $vector, bool $binary): array
    {
        if ($vector === null) {
            return ['lexical_documents', 'ts_rank(v.simple_tsvector, plainto_tsquery(\'simple\', ?)) DESC', [$query]];
        }
        if ($binary) {
            return ['vector_documents_binary',
                'v.quantized::bit(1024) OPERATOR(ext.<~>) ext.binary_quantize(?::ext.halfvec(1024))::bit(1024)', [$vector]];
        }

        return ['vector_documents_halfvec', 'v.embedding::ext.halfvec(1024) OPERATOR(ext.<=>) ?::ext.halfvec(1024)', [$vector]];
    }
}
