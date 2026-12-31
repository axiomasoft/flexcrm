<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use FlexCMS\Kernel\Scope\ScopeContext;

interface VaultScopeFactory
{
    public function forContext(ScopeContext $scope): VaultScope;
}
