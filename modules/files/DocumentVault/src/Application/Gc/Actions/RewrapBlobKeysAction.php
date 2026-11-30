<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Gc\Actions;

use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Contracts\WrappedKeyRepository;
use FlexCrm\Modules\DocumentVault\Domain\Crypto\BlobDataKey;

final readonly class RewrapBlobKeysAction
{
    public function __construct(private WrappedKeyRepository $blobs, private VaultKeyManagement $keys) {}

    public function execute(VaultScope $scope): int
    {
        $active = $this->keys->activeKeyId();

        return $this->blobs->rewrapBatch($scope, $active, function (string $old, string $wrapped): string {
            $dek = $this->keys->unwrap($old, BlobDataKey::decode($wrapped));
            try {
                return BlobDataKey::encode($this->keys->wrap($dek)['wrapped_dek']);
            } finally {
                sodium_memzero($dek);
            }
        });
    }
}
