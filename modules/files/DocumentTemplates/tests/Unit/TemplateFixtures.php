<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Tests;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\DocumentTemplates\Contracts\RenderRequestDto;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml\OoxmlSanitizer;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use stdClass;

final class TemplateFixtures
{
    /** @param array<string,mixed> $fields */
    public static function request(array $fields = []): RenderRequestDto
    {
        return RenderRequestDto::fromObject((object) ($fields + [
            'template_code' => 'contract', 'output_format' => 'pdf_a2b',
            'target_drive_id' => FilesTestScope::COMPANY, 'target_folder_node_id' => FilesTestScope::OTHER_COMPANY,
            'idempotency_key' => 'jcs-sha256-v1:'.str_repeat('a', 64), 'snapshot' => new stdClass(),
        ]), new JcsCanonicalizer());
    }

    /** @param array<string,mixed> $fields */
    public static function policy(array $fields = []): stdClass
    {
        $year = (int) date('Y');

        return (object) ($fields + [
            'required' => true, 'basis_code' => 'fz402_art29', 'reporting_year' => $year,
            'retention_years' => 5, 'hold_until' => sprintf('%04d-01-01T00:00:00Z', $year + 6),
        ]);
    }

    /** @param array<string,string> $parts */
    public static function docx(string $body, array $parts = []): string
    {
        return new OoxmlSanitizer()->pack($parts + [
            '[Content_Types].xml' => <<<'XML'
                <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
                    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
                    <Override PartName="/word/document.xml"
                        ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
                </Types>
                XML,
            '_rels/.rels' => <<<'XML'
                <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"
                        Target="word/document.xml"/>
                </Relationships>
                XML,
            'word/document.xml' => self::document($body),
        ]);
    }

    public static function document(string $body): string
    {
        return '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<w:body>'.$body.'</w:body></w:document>';
    }
}
