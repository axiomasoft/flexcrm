<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml;

use DOMDocument;
use DOMElement;
use XMLReader;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;

final class SafeOoxmlXml
{
    public const string WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public static function parse(string $bytes): DOMDocument
    {
        if (str_contains($bytes, "\0") || preg_match('//u', $bytes) !== 1
            || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $bytes) !== 0
            || preg_match('/\A(?:\xEF\xBB\xBF)?<\?xml\s+[^?]*encoding\s*=\s*(["\'])(?!utf-8\1)/i', $bytes) !== 0) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $flags = LIBXML_NONET | (defined('LIBXML_NO_XXE') ? constant('LIBXML_NO_XXE') : 0);
        self::assertStructure($bytes, $flags);
        $xml = new DOMDocument();
        if (!@$xml->loadXML($bytes, $flags) || $xml->doctype !== null || !$xml->documentElement instanceof DOMElement) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        return $xml;
    }

    private static function assertStructure(string $bytes, int $flags): void
    {
        $reader = new XMLReader();
        if (!@$reader->XML($bytes, 'UTF-8', $flags)) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        try {
            $count = 0;
            while (@$reader->read()) {
                $count += 1 + $reader->attributeCount;
                if ($count > 65_536 || $reader->depth > 64 || in_array($reader->nodeType, [
                    XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF,
                ], true) || $reader->namespaceURI === 'http://www.w3.org/2001/XInclude') {
                    throw DocumentTemplatesProblems::fromCode('template_security_violation');
                }
            }
        } finally {
            $reader->close();
        }
    }
}
