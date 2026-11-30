<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface ContentAddressStore
{
    public function keyFor(string $companyId, string $sha256): string;
}
