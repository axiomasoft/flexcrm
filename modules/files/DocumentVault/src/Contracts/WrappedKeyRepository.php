<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

use Closure;

interface WrappedKeyRepository
{
    /** @param Closure(string, string): string $rewrap */
    public function rewrapBatch(VaultScope $scope, string $activeKeyId, Closure $rewrap): int;
}
