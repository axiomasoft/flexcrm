<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface EncryptedObjectWriter
{
    /** @return array{version: string, etag: string} */
    public function promote(VaultBlob $intent, StagedUpload $staged, int $deadline): array;
}
