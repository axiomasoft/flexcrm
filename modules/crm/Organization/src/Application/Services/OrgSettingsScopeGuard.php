<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgValidationException;

final class OrgSettingsScopeGuard
{
    public static function assertReadable(ScopeContext $scope, string $accountId, ?string $companyId, ?string $userId): void
    {
        if ($scope->accountId !== $accountId
            || ($companyId !== null && !in_array($companyId, $scope->visibleScopeIds, true))
            || ($userId !== null && $userId !== $scope->actorId)) {
            throw new OrgValidationException('The active tenant scope does not authorize this setting target.');
        }
    }
}
