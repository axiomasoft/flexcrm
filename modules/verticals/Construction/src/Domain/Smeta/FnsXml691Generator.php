<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Smeta;

use DOMDocument;
use DOMElement;
use DomainException;
use InvalidArgumentException;

final class FnsXml691Generator
{
    /**
     * The caller maps the immutable act, parties and signatories into the
     * FNS element tree. The XSD is a trusted, deployment-pinned FNS schema.
     * Child order is preserved, and attributes are sorted for reproducibility.
     */
    public function generate(array $file, string $schema): string
    {
        if (($file['name'] ?? null) !== 'Файл' || strlen($schema) > 2_097_152) {
            throw new InvalidArgumentException('Expected an FNS file and a local schema.');
        }
        $xsd = new DOMDocument();
        if (!@$xsd->loadXML($schema, LIBXML_NONET) || $xsd->doctype !== null
            || $xsd->documentElement?->namespaceURI !== 'http://www.w3.org/2001/XMLSchema') {
            throw new InvalidArgumentException('Invalid local FNS schema.');
        }
        foreach (['include', 'import', 'redefine', 'override'] as $external) {
            if ($xsd->getElementsByTagNameNS('http://www.w3.org/2001/XMLSchema', $external)->length > 0) {
                throw new InvalidArgumentException('FNS schema must be self-contained.');
            }
        }

        $document = new DOMDocument('1.0', 'windows-1251');
        $document->appendChild($this->element($document, $file, 0));
        if (!@$document->schemaValidateSource($schema)) {
            throw new DomainException('FNS_691_SCHEMA_VALIDATION_FAILED');
        }
        $xml = $document->saveXML();
        if ($xml === false || strlen($xml) > 10_485_760) {
            throw new DomainException('FNS_691_XML_SIZE');
        }
        return $xml;
    }

    private function element(DOMDocument $document, array $node, int $depth): DOMElement
    {
        if ($depth >= 32 || !$this->isName($node['name'] ?? null)) {
            throw new InvalidArgumentException('Invalid FNS element.');
        }
        $element = $document->createElement($node['name']);
        $attributes = $node['attributes'] ?? [];
        ksort($attributes, SORT_STRING);
        foreach ($attributes as $name => $value) {
            if (!$this->isName($name) || $name === 'xmlns' || !is_string($value)) {
                throw new InvalidArgumentException('Invalid FNS attribute.');
            }
            $element->setAttribute($name, $value);
        }
        if (isset($node['text'])) {
            $element->appendChild($document->createTextNode($node['text']));
        }
        foreach ($node['children'] ?? [] as $child) {
            $element->appendChild($this->element($document, $child, $depth + 1));
        }
        return $element;
    }

    private function isName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[\p{L}_][\p{L}\p{N}_.-]{0,79}\z/u', $name) === 1;
    }
}
