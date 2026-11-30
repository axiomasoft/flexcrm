<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface VaultScope
{
    public function companyId(): string;

    /** @return list<?string> */
    public function grantIdentity(): array;
}
