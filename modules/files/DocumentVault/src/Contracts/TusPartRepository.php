<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface TusPartRepository
{
    public function start(VaultScope $scope, object $actor, string $drive, TusUploadOptions $input): string;

    /** @return array{offset: int, length: int} */
    public function status(VaultScope $scope, object $actor, string $upload): array;

    public function reserve(VaultScope $scope, object $actor, string $upload, int $offset, int $size, string $sha256): TusPart;

    public function acknowledge(VaultScope $scope, object $actor, TusPart $part): int;
}
