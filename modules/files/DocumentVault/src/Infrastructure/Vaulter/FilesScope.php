<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Contracts\VaultScope;
use LogicException;

final readonly class FilesScope implements VaultScope
{
    public function __construct(public ScopeContext $context) {}

    public static function context(VaultScope $scope): ScopeContext
    {
        if (!$scope instanceof self) {
            throw new LogicException('Vault tables require a Files tenant scope.');
        }

        return $scope->context;
    }

    public function companyId(): string
    {
        return $this->context->scopeId ?? throw new LogicException('Vault operations require an active company.');
    }

    public function grantIdentity(): array
    {
        $scope = $this->context;

        return [$scope->accountId, $scope->incarnation, $scope->binding?->identityKey(), $scope->scopeId, $scope->actorId, $scope->activeRoleId];
    }
}
