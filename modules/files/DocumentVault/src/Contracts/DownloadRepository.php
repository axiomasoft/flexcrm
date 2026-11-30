<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface DownloadRepository
{
    /** @return array{revision: string, blob: VaultBlob} */
    public function authorize(VaultScope $scope, object $actor, string $nodeId, ?string $revisionId): array;
}
