<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Sites;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Sites\Application\Dtos\SavePageRevisionInput;
use FlexCrm\Modules\Sites\Application\Dtos\SiteBlockInput;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class SavePageRevisionTest extends TestCase
{
    public function testSavePersistsVersionedSnapshotWithHexDigestAndIncrementsVersion(): void
    {
        $inserted = [];
        $updated = [];
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transaction')->willReturnCallback(static fn (Closure $callback): mixed => $callback($db));
        $db->method('selectOne')->willReturn((object) ['version' => 3]);
        $db->method('scalar')->willReturn(4);
        $db->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use (&$inserted): bool {
            $inserted[] = [$sql, $bindings];

            return true;
        });
        $db->method('update')->willReturnCallback(static function (string $sql, array $bindings) use (&$updated): int {
            $updated[] = [$sql, $bindings];

            return 1;
        });

        $repo = new SavePageRevisionRepository($db);
        $input = new SavePageRevisionInput(
            siteId: '01950000-0000-7000-8000-000000000001',
            pageId: '01950000-0000-7000-8000-000000000002',
            expectedVersion: 3,
            schemaVersion: 1,
            title: '  Home  ',
            blocks: [
                new SiteBlockInput('hero', ['text' => 'Welcome', 'url' => '/start'], 'blk-1'),
            ],
        );

        $result = $repo->save(
            '01950000-0000-7000-8000-000000000010',
            '01950000-0000-7000-8000-000000000020',
            $input,
            '01950000-0000-7000-8000-000000000030',
        );

        self::assertSame(5, $result['revisionNo']);
        self::assertSame(4, $result['version']);
        self::assertSame('Home', $result['title']);
        self::assertSame(64, strlen($result['digest']));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $result['digest']);
        self::assertCount(1, $inserted);
        self::assertStringContainsString("decode(?, 'hex')", $inserted[0][0]);
        self::assertSame($result['digest'], $inserted[0][1][7]);
        self::assertSame(5, $updated[0][1][0]);
    }

    public function testCreatePageInsertsPageVersionAndUpdatesDraftPointer(): void
    {
        $inserts = [];
        $updates = [];
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transaction')->willReturnCallback(static fn (Closure $callback): mixed => $callback($db));
        $db->method('selectOne')->willReturn((object) ['id' => '01950000-0000-7000-8000-000000000001']);
        $db->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use (&$inserts): bool {
            $inserts[] = [$sql, $bindings];

            return true;
        });
        $db->method('update')->willReturnCallback(static function (string $sql, array $bindings) use (&$updates): int {
            $updates[] = [$sql, $bindings];

            return 1;
        });

        $repo = new SavePageRevisionRepository($db);
        $result = $repo->createPage(
            '01950000-0000-7000-8000-000000000010',
            '01950000-0000-7000-8000-000000000020',
            '01950000-0000-7000-8000-000000000001',
            1,
            'Landing',
            [['id' => 'intro', 'type' => 'spacer', 'props' => []]],
        );

        self::assertSame(1, $result['revisionNo']);
        self::assertSame(1, $result['version']);
        self::assertCount(2, $inserts);
        self::assertStringContainsString('INSERT INTO sites.pages', $inserts[0][0]);
        self::assertStringContainsString("decode(?, 'hex')", $inserts[1][0]);
        self::assertSame($result['digest'], $inserts[1][1][6]);
        self::assertCount(1, $updates);
        self::assertStringContainsString('SET draft_no = 1', $updates[0][0]);
    }

    public function testSaveRejectsVersionConflictAndMissingPage(): void
    {
        $missingDb = $this->createMock(ConnectionInterface::class);
        $missingDb->method('transaction')->willReturnCallback(static fn (Closure $callback): mixed => $callback($missingDb));
        $missingDb->method('selectOne')->willReturn(null);

        $repo = new SavePageRevisionRepository($missingDb);
        $input = new SavePageRevisionInput('01950000-0000-7000-8000-000000000001', '01950000-0000-7000-8000-000000000002', 2, 1, 'Home', []);
        try {
            $repo->save('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-000000000020', $input);
            self::fail('Expected sites.page_not_found DomainProblem');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::NotFound, $error->category);
            self::assertSame('sites.page_not_found', $error->errorCode);
        }

        $conflictDb = $this->createMock(ConnectionInterface::class);
        $conflictDb->method('transaction')->willReturnCallback(static fn (Closure $callback): mixed => $callback($conflictDb));
        $conflictDb->method('selectOne')->willReturn((object) ['version' => 5]);

        try {
            $repo->save('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-000000000020', $input, connection: $conflictDb);
            self::fail('Expected sites.version_conflict DomainProblem');
        } catch (DomainProblem $error) {
            self::assertSame(ProblemCategory::Conflict, $error->category);
            self::assertSame('sites.version_conflict', $error->errorCode);
            self::assertSame(['currentVersion' => 5], $error->context);
        }
    }

    public function testRepositoryRejectsUnsafeBlocksAndInvalidMetadata(): void
    {
        $db = $this->createMock(ConnectionInterface::class);
        $repo = new SavePageRevisionRepository($db);

        $unsafeBlocks = [
            [['type' => 'hero', 'props' => ['text' => '<script>alert(1)</script>']]],
            [['type' => 'hero', 'props' => ['text' => '\u003cscript\u003e']]],
            [['type' => 'button', 'props' => ['url' => 'javascript:alert(1)']]],
            [['type' => 'image', 'props' => ['src' => 'data:text/html;base64,PHNjcmlwdD4=']]],
            [['type' => 'button', 'props' => ['href' => 'vbscript:msgbox(1)']]],
            [['type' => 'hero', 'props' => ['onclick' => 'alert(1)']]],
            [['type' => 'unknown', 'props' => []]],
            [['id' => '../bad', 'type' => 'text', 'props' => []]],
            [['type' => 'image', 'props' => ['assetRef' => 'not-a-uuid']]],
        ];

        foreach ($unsafeBlocks as $blocks) {
            try {
                $repo->sanitizeBlocks($blocks);
                self::fail('Expected DomainProblem for unsafe block payload.');
            } catch (DomainProblem $error) {
                self::assertSame(ProblemCategory::Validation, $error->category);
                self::assertSame('sites.blocks_invalid', $error->errorCode);
            }
        }

        foreach ([0, -1] as $schemaVersion) {
            $input = new SavePageRevisionInput('01950000-0000-7000-8000-000000000001', '01950000-0000-7000-8000-000000000002', 1, $schemaVersion, 'Home', []);
            try {
                $repo->save('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-000000000020', $input);
                self::fail('Expected schema version validation failure.');
            } catch (DomainProblem $error) {
                self::assertSame('sites.schema_version_invalid', $error->errorCode);
            }
        }

        foreach (['   ', str_repeat('a', 201)] as $badTitle) {
            $input = new SavePageRevisionInput('01950000-0000-7000-8000-000000000001', '01950000-0000-7000-8000-000000000002', 1, 1, $badTitle, []);
            try {
                $repo->save('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-000000000020', $input);
                self::fail('Expected title validation failure.');
            } catch (DomainProblem $error) {
                self::assertSame('sites.title_invalid', $error->errorCode);
            }
        }
    }

    public function testSaveRestoresAndCopiesFromSourceRevision(): void
    {
        $inserted = [];
        $updated = [];
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('transaction')->willReturnCallback(static fn (Closure $callback): mixed => $callback($db));
        $db->method('selectOne')->willReturnOnConsecutiveCalls(
            (object) ['version' => 2],
            (object) [
                'title' => 'Archived Landing',
                'blocks' => json_encode([['id' => 'blk-old', 'type' => 'hero', 'props' => ['text' => 'Restored']]], JSON_THROW_ON_ERROR),
                'schemaVersion' => 1,
            ],
            (object) ['version' => 3],
            (object) [
                'title' => 'Other Page',
                'blocks' => json_encode([['id' => 'blk-copy', 'type' => 'text', 'props' => ['text' => 'Copied']]], JSON_THROW_ON_ERROR),
                'schemaVersion' => 1,
            ],
        );
        $db->method('scalar')->willReturnOnConsecutiveCalls(2, 3);
        $db->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use (&$inserted): bool {
            $inserted[] = [$sql, $bindings];

            return true;
        });
        $db->method('update')->willReturnCallback(static function (string $sql, array $bindings) use (&$updated): int {
            $updated[] = [$sql, $bindings];

            return 1;
        });

        $repo = new SavePageRevisionRepository($db);
        $restored = $repo->save(
            '01950000-0000-7000-8000-000000000010',
            '01950000-0000-7000-8000-000000000020',
            new SavePageRevisionInput(
                siteId: '01950000-0000-7000-8000-000000000001',
                pageId: '01950000-0000-7000-8000-000000000002',
                expectedVersion: 2,
                schemaVersion: 1,
                title: '',
                blocks: [],
                restoreFromRevision: '01950000-0000-7000-8000-000000000099',
            ),
        );

        self::assertSame(3, $restored['revisionNo']);
        self::assertSame(3, $restored['version']);
        self::assertSame('Archived Landing', $restored['title']);
        self::assertSame('blk-old', $restored['blocks'][0]['id']);

        $copied = $repo->save(
            '01950000-0000-7000-8000-000000000010',
            '01950000-0000-7000-8000-000000000020',
            new SavePageRevisionInput(
                siteId: '01950000-0000-7000-8000-000000000001',
                pageId: '01950000-0000-7000-8000-000000000002',
                expectedVersion: 3,
                schemaVersion: 1,
                title: 'Custom Copy Title',
                blocks: [],
                copyFromRevision: '01950000-0000-7000-8000-000000000088',
            ),
        );

        self::assertSame(4, $copied['revisionNo']);
        self::assertSame(4, $copied['version']);
        self::assertSame('Custom Copy Title', $copied['title']);
        self::assertSame('blk-copy', $copied['blocks'][0]['id']);
        self::assertCount(2, $inserted);
        self::assertCount(2, $updated);
    }

    public function testSitesModuleManifestIsNotRegisteredAsServiceProvider(): void
    {
        $providers = file_get_contents(dirname(__DIR__, 5).'/apps/crm/bootstrap/providers.php');
        self::assertIsString($providers);
        self::assertStringNotContainsString('SitesModuleManifest', $providers);
        self::assertStringContainsString('SitesServiceProvider::class', $providers);
    }
}
