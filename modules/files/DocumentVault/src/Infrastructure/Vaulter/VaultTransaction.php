<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;

interface VaultTransaction
{
    /**
     * @template TResult
     * @param callable(Connection): TResult $work
     * @return TResult
     */
    public function run(Connection $connection, ScopeContext $scope, callable $work): mixed;
}
