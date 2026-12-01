<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderClaim;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateEngine;
use FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateVersion;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\DualTrackDocumentRenderer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\LibreOfficePdfExporter;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\RendererSandbox;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlPartCompiler;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlSanitizer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlTemplateRenderer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Typst\TiptapTypstDocument;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Typst\TypstTemplateRenderer;
use FlexCrm\Modules\DocumentTemplates\Domain\Sanitizer\TypstTemplateValidator;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[Group('files-worker-renderers')]
final class DualTrackRenderAtomicLegalHoldAndWorkerMemoryTest extends TestCase
{
    public function testEmbeddedWorkerRendersBothTracksAndDeclaresPdfA2b(): void
    {
        $db = $this->createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $sandbox = new RendererSandbox(new ConnectionHygiene($db));
        $sanitizer = new OoxmlSanitizer();
        $renderer = new DualTrackDocumentRenderer(
            new TypstTemplateRenderer(new TypstTemplateValidator(), new TiptapTypstDocument(), $sandbox),
            new OoxmlTemplateRenderer($sanitizer, new OoxmlPartCompiler(), $sandbox),
            new LibreOfficePdfExporter($sandbox),
        );
        $source = file_get_contents(dirname(__DIR__, 2).'/src/Infrastructure/Typst/typst-templates/t-13.typ');
        $typst = $renderer->render($this->claim(TemplateEngine::TypstSystem, 't-13', 'pdf_a2b',
            '{"number":"13","rows":[1,"Тестовый сотрудник",1,"Январь",20,160]}', $source), $source);
        self::assertStringStartsWith('%PDF-1.7', $typst->bytes);
        self::assertStringContainsString('pdfaid:conformance', $typst->bytes);

        $source = TemplateFixtures::docx(<<<'XML'
            <w:p><w:r><w:t>{</w:t></w:r><w:r><w:t>{deal.title}}</w:t></w:r></w:p>
            <w:p><w:r><w:t>{{#each items}}</w:t></w:r></w:p>
            <w:p><w:r><w:t>{{this.name}} {{money_ru this.price}}</w:t></w:r></w:p>
            <w:p><w:r><w:t>{{/each}}</w:t></w:r></w:p>
            XML);
        $snapshot = '{"deal":{"title":"Договор & документы"},"items":[{"name":"работа","price":"3456.01"}]}';
        $docx = $renderer->render($this->claim(TemplateEngine::DeclarativeOoxml, 'contract', 'docx', $snapshot, $source), $source);
        $xml = $sanitizer->inspect($docx->bytes)['word/document.xml'];
        self::assertStringContainsString('Договор &amp; документы', $xml);
        self::assertStringContainsString('работа 3 456,01 ₽', $xml);
        $pdf = $renderer->render($this->claim(TemplateEngine::DeclarativeOoxml, 'contract', 'pdf_a2b', $snapshot, $source), $source);
        self::assertStringStartsWith('%PDF-1.7', $pdf->bytes);
        self::assertStringContainsString('pdfaid:conformance', $pdf->bytes);
    }

    public function testConcurrentSandboxProcessesFitWorkerCgroup(): void
    {
        $autoload = getenv('FILES_TEST_AUTOLOAD') ?: dirname(__DIR__, 5).'/apps/files/vendor/autoload.php';
        $class = <<<'PHP'
            require $argv[1];
            require $argv[2];
            require $argv[3];
            $runner = new \FlexCrm\Modules\DocumentTemplates\Infrastructure\LibreOffice\RendererSandbox(
                new \FlexChassis\Runtime\ConnectionHygiene(new \Illuminate\Database\DatabaseManager(
                    new \Illuminate\Container\Container(), new \Illuminate\Database\Connectors\ConnectionFactory(new \Illuminate\Container\Container())
                )),
            );
            echo $runner->run(['/usr/local/bin/node', '--jitless', '--max-old-space-size=96', '-e',
                'const bytes = Buffer.alloc(32 * 1024 * 1024, 1); setTimeout(() => console.log(bytes[0]), 1500)'], [], 1024);
            PHP;
        $root = dirname(__DIR__, 5);
        $argv = [PHP_BINARY, '-r', $class, $autoload, $root.'/packages/runtime/src/bootstrap.php', $root.'/apps/files/bootstrap/providers.php'];
        $processes = [new Process($argv, timeout: 10), new Process($argv, timeout: 10)];
        foreach ($processes as $process) {
            $process->start();
        }
        try {
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                self::assertSame("1\n", $process->getOutput());
            }
            foreach ([1, 2] as $slot) {
                $peak = (int) file_get_contents('/sys/fs/cgroup/flexcrm-render-'.$slot.'/memory.peak');
                self::assertGreaterThan(32 * 1024 * 1024, $peak);
                self::assertLessThanOrEqual(384 * 1024 * 1024, $peak);
            }
            self::assertLessThanOrEqual(1792 * 1024 * 1024, (int) file_get_contents('/sys/fs/cgroup/memory.peak'));
        } finally {
            foreach ($processes as $process) {
                $process->stop(0, 9);
            }
        }
    }

    private function claim(TemplateEngine $engine, string $code, string $format, string $snapshot, string $source): RenderClaim
    {
        $version = new TemplateVersion(FilesTestScope::COMPANY, FilesTestScope::COMPANY, $code, $engine,
            FilesTestScope::COMPANY, FilesTestScope::COMPANY, hash('sha256', $source));

        return new RenderClaim(FilesTestScope::COMPANY, FilesTestScope::COMPANY, $version, FilesTestScope::COMPANY,
            FilesTestScope::COMPANY, $format, $snapshot, null);
    }
}
