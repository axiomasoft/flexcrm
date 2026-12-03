<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;

interface VaultScopeFactory
{
    public function forContext(ScopeContext $scope): VaultScope;
}
