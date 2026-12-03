<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Infrastructure\Ooxml;

use DOMElement;
use DOMXPath;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use RuntimeException;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Security\DocxZipArchiveGuard;
use ZipArchive;

final class OoxmlSanitizer
{
    private const int MAX_PART = 8_388_608;
    private const int MAX_TOTAL = 52_428_800;
    private const string BLOCKED = '~(?:vba|macroenabled|activex|oleobject|attachedtemplate|afchunk|embeddedpackage)~i';

    /** @return array<string,string> */
    public function inspect(string $bytes): array
    {
        if (!str_starts_with($bytes, "PK\x03\x04") || strlen($bytes) > self::MAX_TOTAL) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $parts = $this->unpack($bytes);
        foreach ($parts as $name => $contents) {
            if (preg_match('~(?:^|/)(?:activex|embeddings)/|\.bin$~i', $name) === 1) {
                unset($parts[$name]);
            } elseif (preg_match('/\.(?:xml|rels)$/i', $name) === 1) {
                $parts[$name] = $this->sanitizeXml($contents);
            }
        }
        if (!isset($parts['word/document.xml'], $parts['[Content_Types].xml'], $parts['_rels/.rels'])) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }
        $guard = new DocxZipArchiveGuard(new ExchangeOptions(
            zipMaxEntries: 2000, zipMaxEntryBytes: self::MAX_PART, zipMaxTotalBytes: self::MAX_TOTAL, zipMaxRatio: 100,
        ));
        try {
            // The upstream guard refuses active attributes. Check the sanitized archive it can admit.
            $guard->assertSafe($this->pack($parts));
        } catch (ExchangeException $failure) {
            if ($failure->problemCode() === 'exchange_runtime_failed') {
                throw DocumentTemplatesProblems::fromCode('renderer_unavailable', 503);
            }
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        return $parts;
    }

    /** @return array<string,string> */
    private function unpack(string $bytes): array
    {
        $path = $this->temp();
        $zip = new ZipArchive();
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Cannot write the OOXML inspection file.');
            }
            if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
                throw DocumentTemplatesProblems::fromCode('template_security_violation');
            }
            try {
                if ($zip->numFiles > 2000) {
                    throw DocumentTemplatesProblems::fromCode('template_security_violation');
                }
                $total = 0;
                $seen = $parts = [];
                for ($index = 0; $index < $zip->numFiles; ++$index) {
                    $entry = $zip->statIndex($index, ZipArchive::FL_ENC_RAW);
                    $name = $entry['name'] ?? '';
                    $key = strtolower($name);
                    if ($entry === false || strlen($name) > 512 || preg_match('~\A[A-Za-z0-9_\[\].-]+(?:/[A-Za-z0-9_\[\].-]+)*/?\z~', $name) !== 1
                        || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $name) === 1 || isset($seen[$key])
                        || $entry['encryption_method'] !== ZipArchive::EM_NONE
                        || !$zip->getExternalAttributesIndex($index, $system, $attributes)
                        || !in_array(($attributes >> 16) & 0170000, [0, 0100000, 0040000], true)
                        || $entry['size'] < 0 || $entry['comp_size'] < 0
                        || $entry['size'] > self::MAX_PART || $entry['size'] > 100 * $entry['comp_size']
                        || ($total += $entry['size']) > self::MAX_TOTAL) {
                        throw DocumentTemplatesProblems::fromCode('template_security_violation');
                    }
                    $seen[$key] = true;
                    if (str_ends_with($name, '/')) {
                        if ($entry['size'] !== 0) {
                            throw DocumentTemplatesProblems::fromCode('template_security_violation');
                        }
                        continue;
                    }
                    $part = $zip->getFromIndex($index, self::MAX_PART + 1);
                    if ($part === false || strlen($part) !== $entry['size']) {
                        throw DocumentTemplatesProblems::fromCode('template_security_violation');
                    }
                    $parts[$name] = $part;
                }

                return $parts;
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }

    /** @param array<string,string> $parts */
    public function pack(array $parts): string
    {
        $path = $this->temp();
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot write the OOXML package.');
            }
            try {
                foreach ($parts as $name => $data) {
                    if (!$zip->addFromString($name, $data) || !$zip->setCompressionName($name, ZipArchive::CM_STORE)) {
                        throw new RuntimeException('Cannot write an OOXML package part.');
                    }
                }
            } finally {
                $closed = $zip->close();
            }
            $output = $closed ? file_get_contents($path) : false;

            return $output === false ? throw new RuntimeException('Cannot read the OOXML package.') : $output;
        } finally {
            unlink($path);
        }
    }

    private function sanitizeXml(string $contents): string
    {
        $xml = SafeOoxmlXml::parse($contents);
        $xpath = new DOMXPath($xml);
        foreach ($xpath->query('//comment() | //processing-instruction()') as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach ($xpath->query('//*') as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $local = strtolower($node->localName);
            if ($local === 'override' && $node->getAttribute('PartName') === '/word/document.xml'
                && $node->getAttribute('ContentType') === 'application/vnd.ms-word.document.macroEnabled.main+xml') {
                $node->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml');
            }
            if (in_array($local, ['attachedtemplate', 'altchunk', 'object', 'control', 'fldsimple', 'fldchar', 'instrtext', 'delinstrtext'], true)
                || ($local === 'relationship' && $this->unsafeRelationship($node))
                || (in_array($local, ['default', 'override'], true)
                    && (preg_match(self::BLOCKED, $node->getAttribute('ContentType').' '.$node->getAttribute('PartName')) === 1
                        || strtolower($node->getAttribute('Extension')) === 'bin'))) {
                $node->parentNode?->removeChild($node);
                continue;
            }
            foreach (iterator_to_array($node->attributes) as $attribute) {
                if (strtolower($attribute->localName) === 'link') {
                    $node->removeAttributeNode($attribute);
                }
            }
        }
        if ($xml->documentElement === null) {
            throw DocumentTemplatesProblems::fromCode('template_security_violation');
        }

        return $xml->saveXML() ?: throw DocumentTemplatesProblems::fromCode('template_security_violation');
    }

    private function unsafeRelationship(DOMElement $node): bool
    {
        $type = $node->getAttribute('Type');
        $target = $node->getAttribute('Target');
        $mode = $node->getAttribute('TargetMode');
        if (preg_match(self::BLOCKED, $type.' '.rawurldecode($target)) === 1 || preg_match('/\.bin(?:$|[?#])/i', $target) === 1) {
            return true;
        }
        if (strcasecmp($mode, 'External') === 0) {
            return !str_ends_with($type, '/hyperlink')
                || preg_match('~\A(?:https://[^\s/?#]+[^\s]*|mailto:[^\s]+)\z~i', $target) !== 1;
        }

        return ($mode !== '' && $mode !== 'Internal') || preg_match('~(?:^//|:|\\\\|[?#])~', rawurldecode($target)) === 1;
    }

    private function temp(): string
    {
        return tempnam(sys_get_temp_dir(), 'files-templates-') ?: throw new RuntimeException('Cannot create an OOXML scratch file.');
    }
}
