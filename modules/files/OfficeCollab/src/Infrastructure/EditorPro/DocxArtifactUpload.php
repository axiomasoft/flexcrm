<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro;

use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use RuntimeException;

final class DocxArtifactUpload implements StagedUpload
{
    private readonly string $digest;

    public function __construct(private string $bytes, private readonly string $mime)
    {
        $this->digest = hash('sha256', $bytes);
    }

    public function readStream(): mixed
    {
        $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot open a DOCX artifact stream.');
        }
        if (fwrite($stream, $this->bytes) !== $this->sizeBytes() || !rewind($stream)) {
            fclose($stream);
            throw new RuntimeException('Cannot stage a DOCX artifact.');
        }

        return $stream;
    }

    public function sha256(): string
    {
        return $this->digest;
    }

    public function sizeBytes(): int
    {
        return strlen($this->bytes);
    }

    public function detectedMime(): ?string
    {
        return $this->mime;
    }

    public function discard(): void
    {
        $this->bytes = '';
    }
}
