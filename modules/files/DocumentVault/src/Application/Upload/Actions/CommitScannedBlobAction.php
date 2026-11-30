<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Upload\Actions;

use FlexCrm\Modules\DocumentVault\Contracts\BlobUploadRepository;
use FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore;
use FlexCrm\Modules\DocumentVault\Contracts\EncryptedObjectWriter;
use FlexCrm\Modules\DocumentVault\Contracts\StagedUpload;
use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;

final readonly class CommitScannedBlobAction
{
    public function __construct(
        private BlobUploadRepository $blobs,
        private EncryptedObjectWriter $storage,
        private ContentAddressStore $content,
        private VaultKeyManagement $keys,
    ) {}

    public function execute(VaultScope $scope, StagedUpload $staged, int $deadline): void
    {
        $key = $this->content->keyFor($scope->companyId(), $staged->sha256());
        $dek = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        try {
            $wrapped = $this->keys->wrap($dek);
        } finally {
            sodium_memzero($dek);
        }
        $intent = $this->blobs->reserve($scope, $key, $staged->sha256(), $staged->sizeBytes(), $wrapped);
        $identity = $this->storage->promote($intent, $staged, $deadline);
        $this->blobs->commit($scope, $intent, $identity);
    }
}
