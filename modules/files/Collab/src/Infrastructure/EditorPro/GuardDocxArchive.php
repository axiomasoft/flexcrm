<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro;

use FlexCrm\Modules\Collab\Contracts\DocxArchiveGuard;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxLimits;
use FlexCrm\Modules\Collab\Domain\Exchange\UnsafeDocx;
use RuntimeException;
use XMLReader;
use ZipArchive;

final class GuardDocxArchive implements DocxArchiveGuard
{
    private const int MAX_XML_DEPTH = 256;
    private const int MAX_RELS_BYTES = 256 * 1024;
    private const int S_IFMT = 0170000;
    private const int S_IFREG = 0100000;
    private const int S_IFDIR = 0040000;
    private const int S_IFLNK = 0120000;
    private const string XINCLUDE_NS = 'http://www.w3.org/2001/XInclude';
    private const array HYPERLINK_REL_TYPES = [
        'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink',
        'http://purl.oclc.org/ooxml/officeDocument/relationships/hyperlink',
    ];

    public function assertSafe(string $bytes): void
    {
        if (strlen($bytes) < 22 || !str_starts_with($bytes, "PK\x03\x04") || strlen($bytes) > DocxLimits::BYTES) {
            throw new UnsafeDocx();
        }

        $path = tempnam(sys_get_temp_dir(), 'files-docx-');
        if ($path === false) {
            throw new RuntimeException('Cannot open a DOCX inspection file.');
        }

        $zip = new ZipArchive();
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Cannot write the DOCX inspection file.');
            }
            if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new UnsafeDocx();
            }
            try {
                $this->inspectArchive($zip);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    private function inspectArchive(ZipArchive $zip): void
    {
        $count = $zip->numFiles;
        if ($count < 1 || $count > DocxLimits::ENTRIES) {
            throw new UnsafeDocx();
        }

        $seen = [];
        $entries = [];
        $declaredTotal = 0;
        $hasContentTypes = false;
        $hasMainDocument = false;

        for ($i = 0; $i < $count; $i++) {
            $stat = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
            if (!is_array($stat)) {
                throw new UnsafeDocx();
            }

            $rawName = $stat['name'];
            $this->assertSafeName($rawName, $seen);
            $this->assertSafeExternalAttrs($zip, $i);

            if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                throw new UnsafeDocx();
            }

            $size = $stat['size'];
            $compSize = $stat['comp_size'];
            if ($size < 0 || $compSize < 0 || $size > DocxLimits::BYTES) {
                throw new UnsafeDocx();
            }

            if (str_ends_with($rawName, '/')) {
                if ($size > 0) {
                    throw new UnsafeDocx();
                }

                continue;
            }

            $declaredTotal += $size;
            if ($declaredTotal > DocxLimits::BYTES) {
                throw new UnsafeDocx();
            }
            if ($size > 0 && ($compSize === 0 || ($size / $compSize) > DocxLimits::RATIO)) {
                throw new UnsafeDocx();
            }

            $lower = strtolower($rawName);
            if (str_starts_with($lower, 'word/embeddings/') || str_starts_with($lower, 'word/activex/')
                || str_ends_with($lower, '/vbaproject.bin')) {
                throw new UnsafeDocx();
            }
            if ($lower === '[content_types].xml') {
                $hasContentTypes = true;
            } elseif ($lower === 'word/document.xml') {
                $hasMainDocument = true;
            }

            $isRels = str_ends_with($lower, '.rels');
            $isXml = str_ends_with($lower, '.xml');
            if ($isRels && $size > self::MAX_RELS_BYTES) {
                throw new UnsafeDocx();
            }

            $entries[$i] = [$size, $isRels, $isXml];
        }

        $actualTotal = 0;
        foreach ($entries as $i => [$size, $isRels, $isXml]) {
            $remaining = DocxLimits::BYTES - $actualTotal;
            $content = $this->readBoundedEntry($zip, $i, $size, $remaining, keep: $isRels || $isXml);
            $actualTotal += $size;

            if ($isRels) {
                $this->assertSafeXmlText($content);
                $this->assertRelationshipSchemes($content);
            } elseif ($isXml) {
                $this->assertSafeXmlText($content);
                $this->assertSafeXmlStructure($content);
            }
        }

        if (!$hasContentTypes || !$hasMainDocument) {
            throw new UnsafeDocx();
        }
    }

    /**
     * @param array<string, true> $seen
     */
    private function assertSafeName(string $name, array &$seen): void
    {
        if ($name === '' || str_contains($name, "\0") || !mb_check_encoding($name, 'UTF-8')) {
            throw new UnsafeDocx();
        }
        if (str_starts_with($name, '/')
            || str_contains($name, '\\')
            || preg_match('/^[A-Za-z]:/', $name) === 1
            || preg_match('#(?:^|/)\.\.?(?:/|$)#', rtrim($name, '/')) === 1) {
            throw new UnsafeDocx();
        }

        $key = strtolower(rtrim($name, '/'));
        if ($key === '' || isset($seen[$key])) {
            throw new UnsafeDocx();
        }
        $seen[$key] = true;
    }

    private function assertSafeExternalAttrs(ZipArchive $zip, int $index): void
    {
        $opsys = 0;
        $attr = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attr) || !is_int($attr)) {
            return;
        }
        $mode = ($attr >> 16) & self::S_IFMT;
        if ($mode === self::S_IFLNK || ($mode !== 0 && $mode !== self::S_IFREG && $mode !== self::S_IFDIR)) {
            throw new UnsafeDocx();
        }
    }

    private function readBoundedEntry(ZipArchive $zip, int $index, int $expectedSize, int $remainingTotal, bool $keep): string
    {
        $stream = $zip->getStreamIndex($index);
        if (!is_resource($stream)) {
            throw new UnsafeDocx();
        }

        $buf = '';
        $received = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65_536);
                if ($chunk === false) {
                    throw new UnsafeDocx();
                }
                if ($chunk === '') {
                    continue;
                }
                $received += strlen($chunk);
                if ($received > $expectedSize || $received > DocxLimits::BYTES || $received > $remainingTotal) {
                    throw new UnsafeDocx();
                }
                if ($keep) {
                    $buf .= $chunk;
                }
            }
        } finally {
            fclose($stream);
        }

        if ($received !== $expectedSize) {
            throw new UnsafeDocx();
        }

        return $buf;
    }

    private function assertSafeXmlText(string $xml): void
    {
        if (str_contains($xml, "\0") || !mb_check_encoding($xml, 'UTF-8')) {
            throw new UnsafeDocx();
        }
        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY|ELEMENT|ATTLIST)\b|<[A-Za-z0-9_-]*:include\b/i', $xml) === 1
            || str_contains($xml, self::XINCLUDE_NS)) {
            throw new UnsafeDocx();
        }
    }

    private function assertSafeXmlStructure(string $xml): void
    {
        $prevInternal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = @XMLReader::XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        try {
            if (!$reader instanceof XMLReader) {
                throw new UnsafeDocx();
            }
            while ($reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
                    throw new UnsafeDocx();
                }
                if ($reader->depth > self::MAX_XML_DEPTH) {
                    throw new UnsafeDocx();
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI === self::XINCLUDE_NS) {
                    throw new UnsafeDocx();
                }
            }
            if (libxml_get_last_error() !== false) {
                throw new UnsafeDocx();
            }
        } finally {
            if ($reader instanceof XMLReader) {
                $reader->close();
            }
            libxml_clear_errors();
            libxml_use_internal_errors($prevInternal);
        }
    }

    private function assertRelationshipSchemes(string $xml): void
    {
        $prevInternal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = @XMLReader::XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        try {
            if (!$reader instanceof XMLReader) {
                throw new UnsafeDocx();
            }
            while ($reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
                    throw new UnsafeDocx();
                }
                if ($reader->depth > self::MAX_XML_DEPTH) {
                    throw new UnsafeDocx();
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->namespaceURI === self::XINCLUDE_NS) {
                    throw new UnsafeDocx();
                }
                if ($reader->localName !== 'Relationship') {
                    continue;
                }
                if (strtolower($reader->getAttribute('TargetMode') ?? '') !== 'external') {
                    continue;
                }

                $relType = $reader->getAttribute('Type') ?? '';
                $target = $reader->getAttribute('Target') ?? '';
                if (!in_array($relType, self::HYPERLINK_REL_TYPES, true)
                    || preg_match('~\A(?:https://[^\s/?#]+[^\s]*|mailto:[^\s]+)\z~i', $target) !== 1) {
                    throw new UnsafeDocx();
                }
            }
            if (libxml_get_last_error() !== false) {
                throw new UnsafeDocx();
            }
        } finally {
            if ($reader instanceof XMLReader) {
                $reader->close();
            }
            libxml_clear_errors();
            libxml_use_internal_errors($prevInternal);
        }
    }
}
