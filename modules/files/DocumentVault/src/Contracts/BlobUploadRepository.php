<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface BlobUploadRepository
{
    /** @param array{key_id: int|string, wrapped_dek: string} $key */
    public function reserve(VaultScope $scope, string $address, string $digest, int $size, array $key): VaultBlob;

    /** @param array{etag: string, version: string} $identity */
    public function commit(VaultScope $scope, VaultBlob $intent, array $identity): void;
}
