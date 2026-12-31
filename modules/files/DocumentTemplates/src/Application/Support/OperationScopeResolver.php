<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Support;

use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblems;
use FlexCMS\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;

final class OperationScopeResolver
{
    public static function resolve(?ScopeContext $boundScope, OperationContext $ctx): ScopeContext
    {
        if ($boundScope !== null) {
            return $boundScope;
        }

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: (string) $ctx->accountId,
            incarnation: 'active',
            scopeId: (string) $ctx->activeScopeId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [(string) $ctx->activeScopeId],
            actorId: (string) $ctx->actorId,
            activeRoleId: (string) ($ctx->activeRoleId ?? $ctx->actorId),
            searchPath: SchemaSearchPath::from(['files', 'ext']),
            scopeGucNoun: 'company',
        );
    }

    public static function requirePermission(
        AuthFactory $auth,
        ScopeContext $scope,
        string $permission,
    ): Authorizable&Authenticatable {
        $actor = $auth->guard()->user();
        if (!$actor instanceof Authorizable
            || !$actor instanceof Authenticatable
            || $scope->scopeMode->isSystem()
            || $scope->actorId === null
            || $scope->activeRoleId === null
            || (string) $actor->getAuthIdentifier() !== $scope->actorId
            || !$actor->can($permission)) {
            throw DocumentTemplatesProblems::fromCode('access_denied', 403);
        }

        return $actor;
    }

    public static function policyEpoch(ScopeContext $scope, OperationContext $ctx): int
    {
        $raw = $scope->extensionGucs['flexcrm.policy_epoch'] ?? null;
        $fromScope = is_string($raw) && preg_match('/\A[1-9][0-9]{0,15}\z/', $raw) === 1 ? (int) $raw : 1;

        return max(1, $ctx->policyEpoch, $fromScope);
    }
}
