<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Domain\Token;

use Flex\Kernel\Scope\ScopeContext;

interface CollaborationTokenIssuer
{
    /** @return array<string, mixed> */
    public function issue(ScopeContext $scope, object $actor, string $nodeId): array;
}
