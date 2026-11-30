<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface TusUploadRepository
{
    /** @return TusSession|array{node_id:string, revision_id:string} */
    public function prepare(VaultScope $scope, object $actor, string $upload, string $key): TusSession|array;

    /** @return array{node_id:string, revision_id:string} */
    public function complete(VaultScope $scope, object $actor, string $upload, string $key, StagedUpload $prepared): array;
}
