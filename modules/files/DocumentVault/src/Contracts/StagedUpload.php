<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface StagedUpload
{
    /** @return resource */
    public function readStream(): mixed;

    public function sha256(): string;

    public function sizeBytes(): int;

    public function detectedMime(): ?string;

    public function discard(): void;
}
