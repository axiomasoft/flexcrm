<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\Connection;

interface CaldavPasswordStore
{
    public function hash(Connection $db, ScopeContext $scope): ?string;

    public function replace(Connection $db, ScopeContext $scope, string $hash): bool;
}
