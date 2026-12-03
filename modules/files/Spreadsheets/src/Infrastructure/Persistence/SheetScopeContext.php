<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Vaulter\Sheets\Data\WorkbookProblem;

/**
 * Verifies the active bound tenant/company/actor ScopeContext for a spreadsheet HTTP request.
 */
final class SheetScopeContext
{
    public static function resolve(Request $request): ScopeContext
    {
        $scope = $request->attributes->get(ScopeContext::class);
        $actor = $request->user();
        if (!$scope instanceof ScopeContext || !$scope->verifyBinding || $scope->binding === null
            || $scope->scopeMode->isSystem() || !Str::isUuid($scope->scopeId) || !Str::isUuid($scope->activeRoleId)
            || !$actor instanceof Authorizable || !$actor instanceof Authenticatable
            || $scope->actorId !== (string) $actor->getAuthIdentifier()) {
            throw new WorkbookProblem('forbidden', 403);
        }

        return $scope;
    }
}
