<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface BlobObjectDeletion
{
    public function delete(BlobDeletion $blob): void;

    public function exists(BlobDeletion $blob): bool;
}
