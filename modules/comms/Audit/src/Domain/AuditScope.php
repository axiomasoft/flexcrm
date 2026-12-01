<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Domain;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use InvalidArgumentException;

final class AuditScope
{
    public static function requireBound(ScopeContext $scope): void
    {
        if (!$scope->verifyBinding || $scope->binding?->recoveryGeneration === null
            || $scope->gucPrefix !== 'flexcrm' || $scope->scopeGucNoun !== 'company'
            || array_diff($scope->searchPath->schemas, ['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']) !== []
            || !AuditRedactor::uuid($scope->accountId)
            || ($scope->scopeId !== null && !AuditRedactor::uuid($scope->scopeId))
            || (!$scope->scopeMode->isSystem() && (
                ($scope->scopeId === null && $scope->scopeMode !== ScopeMode::HoldingAll)
                || ($scope->scopeId !== null && !in_array($scope->scopeId, $scope->visibleScopeIds, true))
            ))
            || array_filter($scope->visibleScopeIds, static fn (string $id): bool => !AuditRedactor::uuid($id)) !== []) {
            throw new InvalidArgumentException('Audit requires a verified tenant and company scope.');
        }
    }
}
