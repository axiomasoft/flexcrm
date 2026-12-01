<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use LogicException;
use Vaulter\Contracts\Tenancy\TenantResolver;

final readonly class FilesAclActor
{
    public function __construct(
        private DatabaseManager $database,
        private TenantSqlGuard $guard,
        private TenantResolver $tenant,
    ) {}

    public function scope(Authorizable $actor): ?ScopeContext
    {
        try {
            $scope = $this->guard->context(AclReadConnection::active($this->database));
            $tenant = $this->tenant->current();
        } catch (LogicException) {
            return null;
        }
        if (!$actor instanceof Authenticatable || $scope->scopeMode->isSystem()
            || !$scope->verifyBinding || $scope->binding === null
            || $scope->scopeId === null || $scope->scopeId !== $tenant
            || $scope->actorId !== (string) $actor->getAuthIdentifier()
            || !is_string($scope->activeRoleId) || !Str::isUuid($scope->activeRoleId)) {
            return null;
        }

        return $scope;
    }
}
