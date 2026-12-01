<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Acl;

use FlexChassis\Kernel\Scope\ScopeContext;

interface EntityAclProjectionRepository
{
    public function apply(ScopeContext $scope, string $entityType, string $entity, EntityAclSnapshot $snapshot): void;
}
