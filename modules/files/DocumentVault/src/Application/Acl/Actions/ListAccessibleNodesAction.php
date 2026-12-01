<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Acl\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ListAccessibleNodesAction
{
    public function __construct(private AccessibleNodeRepository $nodes) {}

    /** @return list<string> */
    public function execute(ScopeContext $scope, Authorizable $actor, string $drive, ?string $after = null, int $limit = 100): array
    {
        if (!Str::isUuid($drive) || ($after !== null && !Str::isUuid($after)) || $limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Invalid accessible-node page.');
        }

        return $this->nodes->listIds($scope, $actor, $drive, $after, $limit);
    }
}
