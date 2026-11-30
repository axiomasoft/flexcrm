<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Storage;

use FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore;
use Vaulter\Media\Cas\Sha256ContentStore;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

final readonly class VaulterContentAddressStore implements ContentAddressStore
{
    public function __construct(private Sha256ContentStore $store) {}

    public function keyFor(string $companyId, string $sha256): string
    {
        return $this->store->keyFor(BlobScope::tenant($companyId), $sha256);
    }
}
