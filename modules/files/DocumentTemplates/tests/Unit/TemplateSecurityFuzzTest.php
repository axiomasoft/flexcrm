<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\DocumentTemplates\Domain\Sanitizer\TypstTemplateValidator;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlSanitizer;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\SafeOoxmlXml;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Typst\TiptapTypstDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

if (!class_exists(\Vaulter\Support\CheckedStream::class)) {
    final class CheckedStreamShim
    {
        public static function writeFile(string $path, string $bytes): int
        {
            return (int) file_put_contents($path, $bytes);
        }
    }
    class_alias(CheckedStreamShim::class, \Vaulter\Support\CheckedStream::class);
}

final class TemplateSecurityFuzzTest extends TestCase
{
    public static function unsafeTypst(): iterable
    {
        yield 'plugin' => ['#plugin("fixture.wasm")'];
        yield 'plugin alias' => ['#let p = plugin'];
        yield 'recursive macro' => ['#let recurse(x) = recurse(x + 1)'];
        yield 'depth 33' => [str_repeat('(', 33).'1'.str_repeat(')', 33)];
    }

    #[DataProvider('unsafeTypst')]
    public function testUnsafeTypstIsRefused(string $template): void
    {
        $this->expectExceptionMessage('template_security_violation');
        new TypstTemplateValidator()->assertSafe($template);
    }

    public function testBundledTypstPassesStaticValidation(): void
    {
        $paths = glob(dirname(__DIR__, 2).'/src/Infrastructure/Typst/typst-templates/*.typ');
        self::assertCount(6, $paths);
        foreach ($paths as $path) {
            new TypstTemplateValidator()->assertSafe(file_get_contents($path));
        }
    }

    public function testTiptapTextCannotBecomeTypstSource(): void
    {
        $text = '#plugin("fixture.wasm")';
        $result = new TiptapTypstDocument()->compile(json_encode([
            'type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
        ], JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('plugin', $result['source.typ']);
        self::assertSame([$text], json_decode($result['text.json'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTiptapExternalResourceIsRefused(): void
    {
        $this->expectExceptionMessage('template_security_violation');
        new TiptapTypstDocument()->compile('{"type":"doc","content":[{"type":"image","attrs":{"src":"https://example.invalid"}}]}');
    }

    public function testExecutablePartsAndFieldInstructionsAreRemoved(): void
    {
        $source = TemplateFixtures::docx(<<<'XML'
            <w:p><w:r><w:instrText>DDEAUTO fixture</w:instrText><w:instrText>INCLUDETEXT fixture</w:instrText>
                <w:instrText>INCLUDEPICTURE fixture</w:instrText><w:instrText>LINK fixture</w:instrText><w:instrText>DDE fixture</w:instrText>
                <w:t>Keep this</w:t><w:object/><w:control/><w:drawing r:link="rId2"/></w:r></w:p>
            <w:altChunk r:id="rId2"/><w:attachedTemplate r:id="rId2"/>
            XML, [
            'word/vbaProject.bin' => 'fixture',
            'word/activeX/fixture.xml' => '<fixture/>',
            'word/_rels/document.xml.rels' => <<<'XML'
                <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                    <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"
                        Target="file:///nonexistent-fixture" TargetMode="External"/>
                    <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink"
                        Target="https://example.invalid/" TargetMode="External"/>
                </Relationships>
                XML,
        ]);
        $parts = new OoxmlSanitizer()->inspect($source);
        self::assertArrayNotHasKey('word/vbaProject.bin', $parts);
        self::assertArrayNotHasKey('word/activeX/fixture.xml', $parts);
        $document = $parts['word/document.xml'];
        self::assertStringContainsString('Keep this', $document);
        self::assertDoesNotMatchRegularExpression('/DDE|INCLUDE|LINK fixture|altChunk|attachedTemplate|w:object|w:control|r:link/', $document);
        self::assertStringNotContainsString('file:', $parts['word/_rels/document.xml.rels']);
        self::assertStringContainsString('https://example.invalid/', $parts['word/_rels/document.xml.rels']);
    }

    public static function unsafeXml(): iterable
    {
        yield 'DTD' => ['<!DOCTYPE fixture [<!ENTITY fixture SYSTEM "file:///nonexistent-fixture">]><fixture>&fixture;</fixture>'];
        yield 'XInclude' => ['<fixture xmlns:x="http://www.w3.org/2001/XInclude"><x:include href="fixture"/></fixture>'];
        yield 'Malformed' => ['<fixture><unclosed></fixture>'];
    }

    #[DataProvider('unsafeXml')]
    public function testUnsafeXmlIsRefused(string $xml): void
    {
        $this->expectException(DomainProblem::class);
        SafeOoxmlXml::parse($xml);
    }

    public function testZipBombIsRefusedBeforeXmlParsing(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'p56-bomb-');
        try {
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
            self::assertTrue($zip->addFromString('word/document.xml', str_repeat('x', 500_000)));
            self::assertTrue($zip->setCompressionName('word/document.xml', ZipArchive::CM_DEFLATE));
            self::assertTrue($zip->close());
            $this->expectExceptionMessage('template_security_violation');
            new OoxmlSanitizer()->inspect(file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
