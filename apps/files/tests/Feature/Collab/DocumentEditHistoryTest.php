<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Feature\Collab;

use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\DocumentEditHistory;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class DocumentEditHistoryTest extends TestCase
{
    private const array RANGE = ['unit' => 'text', 'path' => [1, 0], 'offset' => 3, 'insert' => 2, 'remove' => 0, 'format' => 0];

    public function testRangesCannotCarryContentOrIdentity(): void
    {
        $log = ['ranges' => [self::RANGE], 'truncated' => false];
        self::assertTrue(DocumentEditHistory::valid($log));
        self::assertFalse(DocumentEditHistory::valid($log + ['actor' => 'forged']));
        foreach ([['text' => 'secret'], ['path' => [-1]], ['offset' => '1'], ['format' => -1], ['unit' => 'other']] as $invalid) {
            self::assertFalse(DocumentEditHistory::valid(['ranges' => [$invalid + self::RANGE]] + $log));
        }
        self::assertFalse(DocumentEditHistory::valid(['ranges' => array_fill(0, 13, self::RANGE)] + $log));
    }

    #[Group('pg-integration')]
    public function testEachReceiptBelongsToOneActorAndTheFirstCoveringCheckpoint(): void
    {
        $host = getenv('TEST_PGHOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('TEST_PGPORT') ?: '5432';
        $connect = static fn (string $db): PDO => new PDO(
            "pgsql:host={$host};port={$port};dbname={$db}",
            getenv('TEST_PGUSERNAME') ?: 'postgres', getenv('TEST_PGPASSWORD') ?: 'testpass',
        );
        $admin = $connect('postgres');
        $database = 'flexcrm_test_edits_'.bin2hex(random_bytes(6));
        $admin->exec("CREATE DATABASE {$database} TEMPLATE template0");
        try {
            $db = new PostgresConnection($connect($database), $database);
            $db->unprepared(<<<'SQL'
                CREATE SCHEMA files;
                CREATE TABLE files.v_documents (id uuid, node_id uuid, tenant_id uuid, type text);
                CREATE TABLE files.v_collaboration_receipts (
                    tenant_id uuid, document_id uuid, generation bigint, seq bigint, update_id char(36),
                    sha256 char(64), committed_at timestamp DEFAULT now()
                );
                SQL);
            $company = UuidV7::generate();
            $actor = UuidV7::generate();
            $other = UuidV7::generate();
            $node = UuidV7::generate();
            $document = UuidV7::generate();
            $first = ['id' => UuidV7::generate(), 'collab_epoch' => 1];
            $second = ['id' => UuidV7::generate(), 'collab_epoch' => 1];
            self::assertSame([], DocumentEditHistory::read($db, $company, $node, $first)['items']);
            $migration = require __DIR__.'/../../../database/migrations/2026_12_23_001102_expand_document_edits.php';
            (new ReflectionMethod($migration, 'upTenant'))->invoke($migration, $db, new RlsPolicyBuilder($db, 'files'));
            $db->table('files.v_documents')->insert([
                'id' => $document, 'node_id' => $node, 'tenant_id' => $company, 'type' => 'vaulter/rich-text',
            ]);
            $edits = ['ranges' => [self::RANGE], 'truncated' => false];
            foreach ([1 => $actor, 2 => $other, 3 => $other] as $seq => $author) {
                $receipt = ['generation' => 1, 'seq' => $seq, 'update_id' => UuidV7::generate(), 'sha256' => hash('sha256', (string) $seq)];
                $db->table('files.v_collaboration_receipts')->insert($receipt + ['tenant_id' => $company, 'document_id' => $document, 'committed_at' => '2026-12-23 09:00:00']);
                if ($seq === 3) {
                    $edits['ranges'][0]['offset'] += self::RANGE['insert'];
                }
                $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                    'actor' => $other, 'origin' => 'client', 'bound_client_id' => 2147483648, 'base_seq' => $seq - 1, 'edit_ranges' => $edits,
                ], JSON_THROW_ON_ERROR));
                $ack = $receipt + ['persisted' => true];
                DocumentEditHistory::append($db, $company, $node, 1, $other, $request, ['seq' => 10] + $ack);
                DocumentEditHistory::append($db, $company, $node, 1, $author, $request, $ack);
                DocumentEditHistory::append($db, $company, $node, 1, $other, $request, $ack);
            }
            foreach ([1 => $first, 3 => $second] as $through => $snapshot) {
                DocumentEditHistory::checkpoint($db, $company, Request::create('/', 'POST', [
                    'type' => 'vaulter/rich-text', 'document' => $node, 'generation' => 1, 'covered_through' => $through,
                ]), ['revision_id' => $snapshot['id']]);
            }
            $items = DocumentEditHistory::read($db, $company, $node, $first)['items'];
            self::assertSame([$actor], array_column($items, 'actor'));
            self::assertEquals([self::RANGE], $items[0]['ranges']);
            $next = DocumentEditHistory::read($db, $company, $node, $second)['items'];
            self::assertSame([$other], array_column($next, 'actor'));
            self::assertSame(4, $next[0]['ranges'][0]['insert']);
            self::assertSame(3, $next[0]['ranges'][0]['offset']);
            self::assertSame([], DocumentEditHistory::read($db, $other, $node, $first)['items']);
            self::assertSame([], DocumentEditHistory::read($db, $company, $other, $first)['items']);
            self::assertSame([], DocumentEditHistory::read($db, $company, $node, ['collab_epoch' => 2] + $first)['items']);

            // V-HISTORY: block_id, ai_assisted, readRange across revisions, and epochChanged.
            $db->unprepared('CREATE TABLE files.recent_nodes (node_id uuid)');
            $mig1103 = require __DIR__.'/../../../database/migrations/revisions/v2/2026_12_23_001103_expand_document_history_seen_and_ai_edits.php';
            (new ReflectionMethod($mig1103, 'upTenant'))->invoke($mig1103, $db, new RlsPolicyBuilder($db, 'files'));
            (new ReflectionMethod($mig1103, 'downTenant'))->invoke($mig1103, $db);
            (new ReflectionMethod($mig1103, 'upTenant'))->invoke($mig1103, $db, new RlsPolicyBuilder($db, 'files'));
            $db->unprepared('CREATE TABLE files.v_document_revisions (tenant_id uuid, document_id uuid, id uuid, number integer, collab_epoch integer, status text DEFAULT \'committed\')');
            $db->table('files.v_document_revisions')->insert([
                ['tenant_id' => $company, 'document_id' => $document, 'id' => $first['id'], 'number' => 1, 'collab_epoch' => 1],
                ['tenant_id' => $company, 'document_id' => $document, 'id' => $second['id'], 'number' => 2, 'collab_epoch' => 1],
            ]);
            $blockRange = self::RANGE + ['block_id' => 'blk_terms_1'];
            self::assertTrue(DocumentEditHistory::valid(['ranges' => [$blockRange], 'truncated' => false]));
            self::assertFalse(DocumentEditHistory::valid(['ranges' => [['block_id' => 'bad id!'] + self::RANGE], 'truncated' => false]));
            $aiThird = ['id' => UuidV7::generate(), 'collab_epoch' => 1];
            $db->table('files.v_document_revisions')->insert([
                ['tenant_id' => $company, 'document_id' => $document, 'id' => $aiThird['id'], 'number' => 3, 'collab_epoch' => 1],
            ]);
            $aiReceipt = ['generation' => 1, 'seq' => 4, 'update_id' => UuidV7::generate(), 'sha256' => hash('sha256', '4')];
            $db->table('files.v_collaboration_receipts')->insert($aiReceipt + ['tenant_id' => $company, 'document_id' => $document, 'committed_at' => '2026-12-23 09:05:00']);
            $aiRequest = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                'actor' => $actor, 'origin' => 'client', 'bound_client_id' => 2147483648, 'base_seq' => 3,
                'edit_ranges' => ['ranges' => [$blockRange], 'truncated' => false],
            ], JSON_THROW_ON_ERROR));
            DocumentEditHistory::append($db, $company, $node, 1, $actor, $aiRequest, $aiReceipt + ['persisted' => true], aiAssisted: true);
            DocumentEditHistory::checkpoint($db, $company, Request::create('/', 'POST', [
                'type' => 'vaulter/rich-text', 'document' => $node, 'generation' => 1, 'covered_through' => 4,
            ]), ['revision_id' => $aiThird['id']]);
            $rangeRead = DocumentEditHistory::readRange(
                $db,
                $company,
                $node,
                ['id' => $first['id'], 'number' => 1, 'collab_epoch' => 1],
                ['id' => $aiThird['id'], 'number' => 3, 'collab_epoch' => 1],
            );
            self::assertFalse($rangeRead['epochChanged']);
            self::assertFalse($rangeRead['missingRevisions']);
            self::assertTrue($rangeRead['items'][0]['ai_assisted']);
            self::assertSame('blk_terms_1', $rangeRead['items'][0]['ranges'][0]['block_id']);
            self::assertSame($actor, $rangeRead['items'][0]['actor']);
            $epochRead = DocumentEditHistory::readRange(
                $db,
                $company,
                $node,
                ['id' => $first['id'], 'number' => 1, 'collab_epoch' => 1],
                ['id' => $aiThird['id'], 'number' => 3, 'collab_epoch' => 2],
            );
            self::assertTrue($epochRead['epochChanged']);
            self::assertSame([], $epochRead['items']);
        } finally {
            $admin->exec("DROP DATABASE {$database} WITH (FORCE)");
        }
    }
}
