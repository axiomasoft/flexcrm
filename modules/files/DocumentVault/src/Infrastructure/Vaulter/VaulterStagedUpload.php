<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use Vaulter\Drive\Uploads\PreparedUpload;

final readonly class VaulterStagedUpload implements StagedUpload
{
    public function __construct(public PreparedUpload $prepared) {}

    public function readStream(): mixed
    {
        return $this->prepared->staged->readStream();
    }

    public function sha256(): string
    {
        return $this->prepared->facts->sha256;
    }

    public function sizeBytes(): int
    {
        return $this->prepared->facts->size;
    }

    public function detectedMime(): ?string
    {
        return $this->prepared->facts->detectedMimeType;
    }

    public function discard(): void
    {
        $this->prepared->discard();
    }
}
