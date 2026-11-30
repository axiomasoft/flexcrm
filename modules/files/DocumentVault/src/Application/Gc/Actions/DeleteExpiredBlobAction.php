<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Gc\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Contracts\BlobGcRepository;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;

final readonly class DeleteExpiredBlobAction
{
    public function __construct(private BlobGcRepository $blobs, private BlobObjectDeletion $objects) {}

    public function execute(VaultScope $scope, string $blobId, DateTimeImmutable $now): bool
    {
        $blob = $this->blobs->claim($scope, $blobId, $now);
        if ($blob === null) {
            return false;
        }
        $this->objects->delete($blob);
        if ($this->objects->exists($blob)) {
            return false;
        }

        return $this->blobs->finish($scope, $blob);
    }
}
