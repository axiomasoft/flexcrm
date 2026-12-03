<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Contracts;

use FlexCrm\Modules\Collab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use Illuminate\Database\ConnectionInterface;

interface PermissionVersionBumpPort
{
    /** Stage a version change on the caller's verified, active PostgreSQL transaction. */
    public function bump(ConnectionInterface $db, string $company, PermissionScope $scope, bool $waitForFence = true): PermissionChanged;
}
