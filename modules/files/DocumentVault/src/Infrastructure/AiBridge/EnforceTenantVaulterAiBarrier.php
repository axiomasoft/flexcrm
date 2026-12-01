<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class EnforceTenantVaulterAiBarrier
{
    public function __construct(
        private OfficeAccessAuthority $authority,
        private TariffEntitlementRestriction $tariffs,
        private OfficeExecutionScope $scope,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $principal = $this->authority->authenticate($request)
            ?? throw new AccessDeniedHttpException('office_scope_required');
        $this->tariffs->assert($principal, $principal->context);

        return $this->scope->run($principal, static fn () => $next($request));
    }
}
