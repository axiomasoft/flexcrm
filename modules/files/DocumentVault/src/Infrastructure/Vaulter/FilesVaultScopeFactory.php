<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScopeFactory;

final class FilesVaultScopeFactory implements VaultScopeFactory
{
    public function forContext(ScopeContext $scope): VaultScope
    {
        return new FilesScope($scope);
    }
}
