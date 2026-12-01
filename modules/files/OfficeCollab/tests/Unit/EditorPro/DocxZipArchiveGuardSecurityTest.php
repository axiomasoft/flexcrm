<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Tests\EditorPro;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\OfficeCollab\Application\Exchange\Actions\QueueDocxExchangeAction;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxSource;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\UnsafeDocx;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\EmbeddedDocxCli;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\GuardDocxArchive;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\DocxExchangeController;
use FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\QueueDocxRequest;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use ZipArchive;

final class DocxZipArchiveGuardSecurityTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function unsafeArchives(): iterable
    {
        foreach (['entry count', 'expanded size', 'compression ratio', 'traversal', 'DTD',
            'external image', 'HTTP hyperlink', 'symlink', 'encrypted ZIP', 'OLE container'] as $fixture) {
            yield $fixture => [$fixture];
        }
    }

    #[DataProvider('unsafeArchives')]
    public function testRejectsBeforeStagingOrLaunchingTheCli(string $fixture): void
    {
        $path = $this->archive($fixture);
        try {
            $bytes = file_get_contents($path);
            self::assertIsString($bytes);
            $guard = new GuardDocxArchive();
            $database = $this->createStub(DatabaseManager::class);
            $database->method('getConnections')->willReturn([]);
            $cli = new EmbeddedDocxCli($guard, new ConnectionHygiene($database),
                '/nonexistent/node', '/nonexistent/cli.js', '/nonexistent/scratch');

            try {
                $cli->import((string) Str::uuid7(), $bytes);
                self::fail('An unsafe archive reached the converter.');
            } catch (UnsafeDocx) {
                self::assertTrue(true);
            }
            unset($bytes);

            $jobs = $this->createMock(DocxExchangeJobs::class);
            $jobs->expects(self::once())->method('replay')->willReturn(null);
            $jobs->expects(self::once())->method('source')->willReturn(new DocxSource((string) Str::uuid7(), 0, 0, null));
            $jobs->expects(self::never())->method('register');
            $artifacts = $this->createMock(DocxArtifactStore::class);
            $artifacts->expects(self::never())->method('store');
            $controller = new DocxExchangeController(new QueueDocxExchangeAction($jobs, $artifacts, $guard), $jobs, $artifacts);
            $request = new QueueDocxRequest(files: ['file' => new UploadedFile($path, 'document.docx', test: true)]);
            $request->attributes->set(ScopeContext::class, FilesTestScope::forCompany());
            $request->setUserResolver(static fn () => new class(['id' => FilesTestScope::ACTOR]) extends GenericUser implements Authorizable {
                public function can($abilities, $arguments = []): bool
                {
                    return true;
                }
            });
            $request->setRouteResolver(static fn (): Route => (new Route('POST', '/docx/import', []))->name('files.editor-pro.docx.import'));
            $request->setValidator(new Validator(new Translator(new ArrayLoader(), 'en'), ['idempotency_key' => 'import-fixture'], ['idempotency_key' => 'required']));

            try {
                $controller->store($request, (string) Str::uuid7());
                self::fail('The import endpoint accepted an unsafe archive.');
            } catch (UnprocessableEntityHttpException $failure) {
                self::assertSame(422, $failure->getStatusCode());
            }
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('safeHyperlinks')]
    public function testPermitsOnlyApprovedExternalHyperlinks(string $scheme): void
    {
        $path = $this->archive($scheme);
        try {
            (new GuardDocxArchive())->assertSafe(file_get_contents($path));
            $this->addToAssertionCount(1);
        } finally {
            unlink($path);
        }
    }

    public static function safeHyperlinks(): iterable
    {
        yield 'HTTPS' => ['HTTPS'];
        yield 'mailto' => ['mailto'];
    }

    private function archive(string $fixture): string
    {
        $path = tempnam(sys_get_temp_dir(), 'p55-docx-');
        self::assertIsString($path);
        if ($fixture === 'OLE container') {
            file_put_contents($path, hex2bin('d0cf11e0a1b11ae1').str_repeat("\0", 512));

            return $path;
        }

        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $xml = $fixture === 'DTD'
            ? '<!DOCTYPE document [<!ENTITY fixture "local text">]><document/>'
            : '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';
        $zip->addFromString('word/document.xml', $xml);
        switch ($fixture) {
            case 'entry count':
                for ($i = 0; $i < 1999; $i++) {
                    $zip->addFromString('fixture-'.$i.'.txt', '');
                }
                break;
            case 'expanded size':
                $content = random_bytes(1024 * 1024).str_repeat('x', 8 * 1024 * 1024);
                for ($i = 0; $i < 6; $i++) {
                    $name = 'fixture-'.$i.'.txt';
                    $zip->addFromString($name, $content);
                    $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
                }
                break;
            case 'compression ratio':
                $zip->addFromString('repeated.txt', str_repeat('x', 100 * 1024));
                $zip->setCompressionName('repeated.txt', ZipArchive::CM_DEFLATE);
                break;
            case 'traversal':
                $zip->addFromString('../fixture.xml', '<fixture/>');
                break;
            case 'symlink':
                $zip->addFromString('link.txt', 'fixture.txt');
                $zip->setExternalAttributesName('link.txt', ZipArchive::OPSYS_UNIX, 0120777 << 16);
                break;
            case 'encrypted ZIP':
                $zip->addFromString('fixture.txt', 'fixture');
                self::assertTrue($zip->setEncryptionName('fixture.txt', ZipArchive::EM_AES_256, 'fixture'));
                break;
            case 'external image':
            case 'HTTP hyperlink':
            case 'HTTPS':
            case 'mailto':
                $target = match ($fixture) {
                    'HTTP hyperlink' => 'http://example.invalid/',
                    'mailto' => 'mailto:fixture@example.invalid',
                    default => 'https://example.invalid/',
                };
                $type = $fixture === 'external image' ? 'image' : 'hyperlink';
                $zip->addFromString('word/_rels/document.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type
                    .'" TargetMode="External" Target="'.$target.'"/></Relationships>');
                break;
        }
        self::assertTrue($zip->close());

        return $path;
    }
}
