<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Services;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Scope\ScopeContext;

final class OrgSettingsScopeGuard
{
    public static function assertReadable(ScopeContext $scope, string $accountId, ?string $companyId, ?string $userId): void
    {
        if ($scope->accountId !== $accountId
            || ($companyId !== null && !in_array($companyId, $scope->visibleScopeIds, true))
            || ($userId !== null && $userId !== $scope->actorId)) {
            throw OrganizationProblems::validationFailed('The active tenant scope does not authorize this setting target.');
        }
    }
}
