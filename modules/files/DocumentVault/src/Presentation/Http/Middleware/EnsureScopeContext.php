<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Control-Plane & Data-Plane middleware verifying verified {@see ScopeContext} + actor binding (`S11`).
 */
final class EnsureScopeContext
{
    public function handle(Request $request, Closure $next): Response
    {
        self::resolve($request);

        return $next($request);
    }

    /**
     * @return array{ScopeContext, Authorizable&Authenticatable}
     */
    public static function resolve(Request $request): array
    {
        $scope = $request->attributes->get(ScopeContext::class);
        $actor = $request->user();

        if (! $scope instanceof ScopeContext
            || ! $actor instanceof Authorizable
            || ! $actor instanceof Authenticatable
            || $scope->scopeMode->isSystem()
            || $scope->actorId === null
            || $scope->activeRoleId === null
            || ! hash_equals(strtolower((string) $actor->getAuthIdentifier()), strtolower($scope->actorId))) {
            throw DocumentVaultProblems::fromCode(
                'scope_required',
                403,
                detail: 'A verified Files company scope and matching actor are required.',
            );
        }

        return [$scope, $actor];
    }
}
