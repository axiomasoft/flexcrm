<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use InvalidArgumentException;

final readonly class BlobDeletion
{
    public function __construct(public string $id, public string $objectKey, public string $disk, public string $version)
    {
        if ($version === '' || $version === 'null' || str_starts_with($version, 'etag:') || $disk !== 'vaulter_s3') {
            throw new InvalidArgumentException('Vault GC requires an immutable version from its dedicated bucket.');
        }
    }
}
