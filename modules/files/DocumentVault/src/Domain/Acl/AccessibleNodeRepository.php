<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Acl;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;

interface AccessibleNodeRepository
{
    /** @return list<string> */
    public function listIds(ScopeContext $scope, Authorizable $actor, string $drive, ?string $after, int $limit): array;
}
