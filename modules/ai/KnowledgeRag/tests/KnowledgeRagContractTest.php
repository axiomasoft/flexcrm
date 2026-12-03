<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag\Tests;

use FlexCrm\Modules\KnowledgeRag\Domain\{CatalogQuery, IngestQueue};
use FlexCrm\Modules\KnowledgeRag\Infrastructure\Database\AnnQuery;
use FlexCrm\Modules\KnowledgeRag\Presentation\RagWireController;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class KnowledgeRagContractTest extends TestCase
{
    public function testPersistentAnnHostSchemaAndQueryShape(): void
    {
        $sql = file_get_contents(dirname(__DIR__).'/src/Infrastructure/Database/knowkit-0.1.0.sql');
        self::assertSame(64, preg_match_all('/^CREATE TABLE [a-z_]+ \(/m', $sql));
        self::assertStringNotContainsString('CREATE TABLE catalog_mounts', $sql);
        self::assertStringNotContainsString('CREATE TEMP', strtoupper($sql));
        self::assertStringContainsString('idx_knk_vec_halfvec_1024_hnsw', $sql);
        self::assertStringContainsString('idx_knk_vec_bit_1024_hnsw', $sql);
        self::assertStringContainsString("SET LOCAL hnsw.iterative_scan = 'relaxed_order'", AnnQuery::SETTINGS);
        self::assertSame(['vector_documents_halfvec', 'v.embedding::ext.halfvec(1024) OPERATOR(ext.<=>) ?::ext.halfvec(1024)', ['[1]']],
            AnnQuery::plan('', '[1]', false));
        self::assertSame('vector_documents_binary', AnnQuery::plan('', '[1]', true)[0]);
    }

    public function testDocsStayWithinCapsAndCatalogQueriesUseOnlyPublicVocabulary(): void
    {
        self::assertSame(IngestQueue::Fast, IngestQueue::forDocument('text/markdown', 100));
        self::assertSame(IngestQueue::Ocr, IngestQueue::forDocument('application/pdf', 20_971_520, 100));
        self::assertSame(IngestQueue::Bulk, IngestQueue::forDocument('application/pdf', 20_971_520, 101));
        self::assertSame('смета гост', CatalogQuery::project('Иван Петров, ivan@example.org, +7 123 456 78 90, смета ГОСТ', ['смета', 'гост']));
        self::assertSame('', CatalogQuery::project('Иван Петров, 123', ['смета']));
        $this->expectException(InvalidArgumentException::class);
        IngestQueue::forDocument('application/pdf', 20_971_521, 1);
    }

    public function testPublishedOperationsMatchControllerAndMcpSchemasAreClosed(): void
    {
        $contracts = dirname(__DIR__, 4).'/contracts/ai/';
        $wire = json_decode(file_get_contents($contracts.'wire-knowkit.json'), true, flags: JSON_THROW_ON_ERROR);
        $routes = [];
        foreach ($wire['x-operations'] as $name => $operation) {
            self::assertSame('POST', $operation['method']);
            self::assertSame($name === 'ai.knowkit.purge_subject', $operation['idempotencyRequired']);
            $routes[$operation['path']] = $name;
        }
        self::assertEquals(RagWireController::ROUTES, $routes);

        $tools = json_decode(file_get_contents($contracts.'knowledge-mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['knowledge_search_chunks', 'knowledge_search_catalogs', 'knowledge_disclose_evidence'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertSame('read', $tool['risk_class']);
            self::assertFalse($tool['input_schema']['additionalProperties']);
        }
    }
}
