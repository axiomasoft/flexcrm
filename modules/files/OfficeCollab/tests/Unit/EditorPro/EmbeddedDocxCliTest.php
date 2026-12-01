<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EmbeddedDocxCli;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\GuardDocxArchive;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class EmbeddedDocxCliTest extends TestCase
{
    public function testRealEmbeddedCliRoundTripsTipTapAndCleansScratch(): void
    {
        $root = dirname(__DIR__, 6);
        $node = getenv('FILES_DOCX_NODE_BINARY') ?: '/usr/local/bin/node';
        $script = getenv('FILES_DOCX_CLI_PATH') ?: $root.'/.private-vendor/vaulter-editor-pro/packages/docx/dist/cli.js';
        $version = new Process([$node, '--version']);
        self::assertSame(0, $version->run());
        self::assertTrue(version_compare(ltrim(trim($version->getOutput()), 'v'), '26.13.1', '>='));
        $libraries = new Process(['/sbin/ldconfig', '-p']);
        self::assertSame(0, $libraries->run());
        self::assertStringContainsString('libatomic.so.1', $libraries->getOutput());

        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $scratch = sys_get_temp_dir().'/p55-'.Str::uuid7();
        mkdir($scratch, 0700);
        $converter = new EmbeddedDocxCli(new GuardDocxArchive(), new ConnectionHygiene($db), $node, $script, $scratch);
        $job = (string) Str::uuid7();
        try {
            $docx = $converter->export($job, ['type' => 'doc', 'content' => [[
                'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'P5.5 round trip']],
            ]]]);
            self::assertStringStartsWith("PK\x03\x04", $docx);
            $document = $converter->import($job, $docx);
            self::assertSame('doc', $document['type']);
            self::assertSame('P5.5 round trip', $document['content'][0]['content'][0]['text']);
            self::assertSame([], glob($scratch.'/docx-*'));
        } finally {
            rmdir($scratch);
        }
    }

    public function testNodeStartsWithoutInheritedEnvironmentInPrivateScratch(): void
    {
        $node = getenv('FILES_DOCX_NODE_BINARY') ?: '/usr/local/bin/node';
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $scratch = sys_get_temp_dir().'/p55-'.Str::uuid7();
        mkdir($scratch, 0700);
        $probe = $scratch.'/probe.cjs';
        file_put_contents($probe, <<<'JS'
            const fs = require('node:fs');
            const request = JSON.parse(fs.readFileSync(0, 'utf8'));
            const isolation = Object.keys(process.env).length === 0
                && process.execArgv.includes('--max-old-space-size=384')
                && (fs.statSync(process.cwd()).mode & 0o777) === 0o700
                && process.cwd().includes('/docx-' + request.request_id);
            const bytes = fs.readFileSync(__dirname + '/fixture.docx');
            fs.writeFileSync(request.output_path, bytes);
            console.log(JSON.stringify({
                version: 1, request_id: request.request_id, ok: isolation,
                docx_path: request.output_path, docx_sha256: require('node:crypto').createHash('sha256').update(bytes).digest('hex'),
            }));
            JS);
        $fixture = $scratch.'/fixture.docx';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($fixture, \ZipArchive::CREATE));
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<document/>');
        self::assertTrue($zip->close());
        $converter = new EmbeddedDocxCli(new GuardDocxArchive(), new ConnectionHygiene($db), $node, $probe, $scratch);
        putenv('FILES_DOCX_ISOLATION_PROBE=must-not-be-inherited');
        try {
            self::assertSame(file_get_contents($fixture), $converter->export((string) Str::uuid7(), ['type' => 'doc']));
            self::assertSame([], glob($scratch.'/docx-*'));
        } finally {
            putenv('FILES_DOCX_ISOLATION_PROBE');
            unlink($probe);
            unlink($fixture);
            rmdir($scratch);
        }
    }

    public function testRefusesToStartWithOpenDatabaseTransaction(): void
    {
        $db = $this->createStub(DatabaseManager::class);
        $connection = $this->createStub(PostgresConnection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $db->method('getConnections')->willReturn(['pgsql' => $connection]);
        $converter = new EmbeddedDocxCli(new GuardDocxArchive(), new ConnectionHygiene($db), '/unused', '/unused', '/unused');
        $this->expectException(RuntimePoisonedException::class);
        $converter->export((string) Str::uuid7(), ['type' => 'doc']);
    }
}
