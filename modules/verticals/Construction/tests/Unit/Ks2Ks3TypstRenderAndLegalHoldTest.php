<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use FlexCrm\Modules\DocumentTemplates\Contracts\LegalHoldPolicyDto;
use FlexCrm\Modules\DocumentTemplates\Domain\Sanitizer\TypstTemplateValidator;
use FlexCrm\Verticals\Construction\Domain\Smeta\FnsXml691Generator;
use FlexCrm\Verticals\Construction\Infrastructure\Smeta\OfficeFilesKsRenderAdapter;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4).'/files/DocumentTemplates/src/Domain/Problems/DocumentTemplatesProblems.php';
require_once dirname(__DIR__, 4).'/files/DocumentTemplates/src/Domain/Sanitizer/TypstTemplateValidator.php';
require_once dirname(__DIR__, 4).'/files/DocumentTemplates/src/Contracts/LegalHoldPolicyDto.php';

final class Ks2Ks3TypstRenderAndLegalHoldTest extends TestCase
{
    public function testBundledFormsPassSystemTemplatePolicy(): void
    {
        $path = dirname(__DIR__, 4).'/files/DocumentTemplates/resources/typst/construction/';
        foreach (['ks2_okud_0322005_v1', 'ks3_okud_0322006_v1'] as $form) {
            $source = file_get_contents($path.$form.'.typ');
            self::assertIsString($source);
            (new TypstTemplateValidator())->assertSafe($source);
            self::assertStringContainsString('json("snapshot.json")', $source);
        }
    }

    public function testConstructionRetentionMatchesFilesPolicyContract(): void
    {
        foreach (['repair_5y' => 5, 'oks_permanent' => 5, 'gph_50y' => 50] as $class => $years) {
            $input = OfficeFilesKsRenderAdapter::legalHold($class, '2026-12-01');
            $hold = LegalHoldPolicyDto::fromObject((object) $input);
            self::assertTrue($hold->required);
            self::assertSame($class, $hold->basisCode);
            self::assertSame($years, $hold->retentionYears);
            self::assertSame($class === 'oks_permanent' ? null : (2027 + $years).'-01-01', $hold->holdUntil?->format('Y-m-d'));
        }
    }

    public function testXmlSerializationIsDeterministicAndUsesLocalSchemaValidation(): void
    {
        // Small schema fixture exercises serialization and validation mechanics.
        $schema = <<<'XSD'
            <xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema">
              <xs:element name="Файл">
                <xs:complexType><xs:sequence><xs:element name="Документ" type="xs:string"/></xs:sequence></xs:complexType>
              </xs:element>
            </xs:schema>
            XSD;
        $generator = new FnsXml691Generator();
        $file = ['name' => 'Файл', 'children' => [['name' => 'Документ', 'text' => 'Смета & работы']]];
        $xml = $generator->generate($file, $schema);
        self::assertSame($xml, $generator->generate($file, $schema));
        self::assertStringContainsString('windows-1251', $xml);
        self::assertStringContainsString('&amp;', $xml);
        $this->expectExceptionMessage('FNS_691_SCHEMA_VALIDATION_FAILED');
        $generator->generate(['name' => 'Файл'], $schema);
    }
}
