<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlPartCompiler;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\SafeOoxmlXml;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class OoxmlWordRunsTest extends TestCase
{
    public function testSplitBracesAndPathMergeAcrossWordRuns(): void
    {
        $xml = TemplateFixtures::document(<<<'XML'
            <w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Agreement {</w:t></w:r>
                <w:r><w:t>{deal.ti</w:t></w:r><w:r><w:rPr><w:i/></w:rPr><w:t>tle}} signed</w:t></w:r></w:p>
            <w:tbl><w:tr><w:tc><w:p><w:r><w:t>{{#each items}}</w:t></w:r></w:p></w:tc></w:tr>
                <w:tr><w:tc><w:p><w:r><w:t>{{name}}</w:t></w:r></w:p></w:tc></w:tr>
                <w:tr><w:tc><w:p><w:r><w:t>{{/each}}</w:t></w:r></w:p></w:tc></w:tr></w:tbl>
            XML);
        $source = new OoxmlPartCompiler()->compile(SafeOoxmlXml::parse($xml)->documentElement);
        $cwd = dirname(__DIR__, 2).'/src/Infrastructure/Ooxml/ooxml-merge';
        $merge = new Process(['node', '--input-type=module', '-e', <<<'JS'
            import {merge} from './merge.mjs'
            import {readFileSync} from 'node:fs'
            const input = JSON.parse(readFileSync(0))
            process.stdout.write(merge([input.source], input.snapshot)[0])
            JS], $cwd, input: json_encode(['source' => $source, 'snapshot' => [
            'deal' => ['title' => 'A & B'], 'items' => [['name' => '<first>'], ['name' => 'second']],
        ]], JSON_THROW_ON_ERROR), timeout: 5);
        $merge->mustRun();
        $output = $merge->getOutput();
        self::assertStringContainsString('Agreement A &amp; B', $output);
        self::assertStringContainsString('<w:rPr><w:b/></w:rPr>', $output);
        self::assertStringContainsString('<w:rPr><w:i/></w:rPr><w:t xml:space="preserve"> signed', $output);
        self::assertStringContainsString('&lt;first&gt;', $output);
        self::assertStringContainsString('second', $output);
        self::assertSame(2, SafeOoxmlXml::parse($output)->getElementsByTagNameNS(SafeOoxmlXml::WORD, 'tr')->length);
    }
}
