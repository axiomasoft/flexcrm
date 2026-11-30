<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Http;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class RequireFilesScope
{
    public function handle(Request $request, Closure $next): Response
    {
        self::resolve($request);

        return $next($request);
    }

    /** @return array{ScopeContext, Authorizable&Authenticatable} */
    public static function resolve(Request $request): array
    {
        $scope = $request->attributes->get(ScopeContext::class);
        $actor = $request->user();
        if (!$scope instanceof ScopeContext || !$actor instanceof Authorizable || !$actor instanceof Authenticatable
            || $scope->scopeMode->isSystem() || $scope->actorId === null || $scope->activeRoleId === null
            || (string) $actor->getAuthIdentifier() !== $scope->actorId) {
            throw new AccessDeniedHttpException();
        }

        return [$scope, $actor];
    }
}
