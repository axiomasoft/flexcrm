<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface BlobReader
{
    /** @return resource */
    public function open(VaultBlob $blob): mixed;
}
