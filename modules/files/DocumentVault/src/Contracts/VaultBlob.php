<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

final readonly class VaultBlob
{
    public function __construct(
        public string $id,
        public string $company,
        public string $scopeKey,
        public string $storageKey,
        public string $sha256,
        public int $size,
        public string $disk,
        public ?string $version,
        public ?string $etag,
        public ?string $keyId,
        public ?string $wrappedKey,
    ) {}
}
