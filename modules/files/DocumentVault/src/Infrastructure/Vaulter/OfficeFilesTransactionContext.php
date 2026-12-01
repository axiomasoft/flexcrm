<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeDescriptor;
use FlexChassis\Runtime\SafeTenantRuntime;
use Illuminate\Database\Connection;
use LogicException;

final readonly class OfficeFilesTransactionContext implements VaultTransaction
{
    public function __construct(private SafeTenantRuntime $runtime) {}

    public function run(Connection $connection, ScopeContext $scope, callable $work): mixed
    {
        return $this->runtime->run($connection, self::forCompany($scope), $work);
    }

    public static function forCompany(ScopeContext $scope): ScopeContext
    {
        if (!$scope->verifyBinding || $scope->binding === null || $scope->gucPrefix !== 'flexcrm'
            || $scope->scopeGucNoun !== 'company' || !is_string($scope->scopeId)
            || preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D', $scope->scopeId) !== 1) {
            throw new LogicException('A binding-verified company scope is required for Vault operations.');
        }

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $scope->accountId,
            incarnation: $scope->incarnation,
            scopeId: $scope->scopeId,
            scopeMode: $scope->scopeMode,
            visibleScopeIds: $scope->visibleScopeIds,
            actorId: $scope->actorId,
            activeRoleId: $scope->activeRoleId,
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            extensionGucs: array_replace($scope->extensionGucs, ['vaulter.tenant_id' => $scope->scopeId]),
            activeRoleSlug: $scope->activeRoleSlug,
            scopeGucNoun: 'company',
            scopeDescriptor: ScopeDescriptor::required('company', 'tenant_id', $scope->scopeId),
            binding: $scope->binding,
            statementTimeoutMs: $scope->statementTimeoutMs,
        );
    }
}
