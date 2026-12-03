<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Domain\Revocation;

interface PermissionVersionRunner
{
    public function bump(string $companyId, PermissionScope $scope): PermissionChanged;
}
