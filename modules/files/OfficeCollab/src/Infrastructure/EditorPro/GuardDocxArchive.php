<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use FlexCrm\Modules\OfficeCollab\Contracts\DocxArchiveGuardPort;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxLimits;
use FlexCrm\Modules\OfficeCollab\Domain\Exchange\UnsafeDocx;
use RuntimeException;
use Vaulter\EditorPro\Exchange\Configuration\ExchangeOptions;
use Vaulter\EditorPro\Exchange\Exceptions\ExchangeException;
use Vaulter\EditorPro\Exchange\Security\DocxZipArchiveGuard;
use XMLReader;
use ZipArchive;

final class GuardDocxArchive implements DocxArchiveGuardPort
{
    private readonly DocxZipArchiveGuard $upstream;

    public function __construct()
    {
        $this->upstream = new DocxZipArchiveGuard(new ExchangeOptions(
            zipMaxEntries: DocxLimits::ENTRIES,
            zipMaxEntryBytes: DocxLimits::BYTES,
            zipMaxTotalBytes: DocxLimits::BYTES,
            zipMaxRatio: DocxLimits::RATIO,
        ));
    }

    public function assertSafe(string $bytes): void
    {
        if (!str_starts_with($bytes, "PK\x03\x04") || strlen($bytes) > DocxLimits::BYTES) {
            throw new UnsafeDocx();
        }

        try {
            $this->upstream->assertSafe($bytes);
        } catch (ExchangeException $failure) {
            if ($failure->problemCode() === 'exchange_runtime_failed') {
                throw new RuntimeException('DOCX archive inspection is unavailable.');
            }

            throw new UnsafeDocx();
        }

        $this->assertSecureHyperlinks($bytes);
    }

    private function assertSecureHyperlinks(string $bytes): void
    {
        // Upstream also allows HTTP hyperlinks. Apply the Files policy to the already bounded XML.
        $path = tempnam(sys_get_temp_dir(), 'files-docx-');
        if ($path === false) {
            throw new RuntimeException('Cannot open a DOCX inspection file.');
        }

        $zip = new ZipArchive();
        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes) || $zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Cannot read the DOCX inspection file.');
            }
            try {
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $name = strtolower($zip->getNameIndex($index) ?: '');
                    if (str_starts_with($name, 'word/embeddings/') || str_starts_with($name, 'word/activex/')
                        || str_ends_with($name, '/vbaproject.bin')) {
                        throw new UnsafeDocx();
                    }
                    if (str_ends_with($name, '.rels')) {
                        $xml = $zip->getFromIndex($index, 256 * 1024 + 1);
                        if (!is_string($xml) || strlen($xml) > 256 * 1024) {
                            throw new UnsafeDocx();
                        }
                        $this->assertRelationshipSchemes($xml);
                    }
                }
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }

    private function assertRelationshipSchemes(string $xml): void
    {
        $reader = new XMLReader();
        if (!$reader->XML($xml, null, LIBXML_NONET)) {
            throw new UnsafeDocx();
        }
        try {
            while ($reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) {
                    throw new UnsafeDocx();
                }
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Relationship'
                    || strtolower($reader->getAttribute('TargetMode') ?? '') !== 'external') {
                    continue;
                }

                $target = $reader->getAttribute('Target') ?? '';
                if (preg_match('~\A(?:https://[^\s/?#]+[^\s]*|mailto:[^\s]+)\z~i', $target) !== 1) {
                    throw new UnsafeDocx();
                }
            }
        } finally {
            $reader->close();
        }
    }
}
