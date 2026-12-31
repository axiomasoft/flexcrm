<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Acl;

use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Scope\ScopeContext;

interface OrgProjectionRepository
{
    public function apply(ScopeContext $scope, EventEnvelope $event, ?string $roleSlug = null): void;
}
