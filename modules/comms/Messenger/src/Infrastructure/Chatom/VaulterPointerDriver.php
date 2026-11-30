<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Chatom;

use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use FlexCrm\Modules\Messenger\Domain\VaulterPointer;
use Illuminate\Http\UploadedFile;

final class VaulterPointerDriver implements StorageDriver
{
    public function store(UploadedFile $file, string $path): never
    {
        throw StorageDriverUnavailableException::forMessage('Use the authorized Vaulter attachment pipeline.');
    }

    public function delete(string $url): bool
    {
        VaulterPointer::parse($url);

        // Files owns custody and releases blobs after retention and PITR checks.
        return false;
    }

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): never
    {
        VaulterPointer::parse($url);

        throw StorageDriverUnavailableException::forMessage('Use the authorized Messenger attachment endpoint.');
    }
}
