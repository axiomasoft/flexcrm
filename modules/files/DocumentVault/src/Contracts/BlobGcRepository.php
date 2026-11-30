<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use DateTimeImmutable;

interface BlobGcRepository
{
    public function claim(VaultScope $scope, string $blobId, DateTimeImmutable $now): ?BlobDeletion;

    public function finish(VaultScope $scope, BlobDeletion $blob): bool;
}
