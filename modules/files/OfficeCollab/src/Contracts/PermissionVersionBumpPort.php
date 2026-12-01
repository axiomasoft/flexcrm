<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Contracts;

use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use Illuminate\Database\ConnectionInterface;

interface PermissionVersionBumpPort
{
    /** Stage a version change on the caller's verified, active PostgreSQL transaction. */
    public function bump(ConnectionInterface $db, string $company, PermissionScope $scope, bool $waitForFence = true): PermissionChanged;
}
