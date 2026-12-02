<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http;

use Closure;
use FlexCrm\Modules\Audit\Domain\{AuditAccess, AuditProblem};
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Adapts verified host/role/bearer admission onto the AuditAccess request attribute. */
final readonly class RequireAuditAccess
{
    public function __construct(private AuditPrincipal $principal) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->attributes->get(AuditAccess::class) instanceof AuditAccess) {
            try {
                $this->principal->resolve($request);
            } catch (AuditProblem) {
                $token = $request->bearerToken();
                if (is_string($token) && $token !== '') {
                    abort(403);
                }
            }
        }

        return $next($request);
    }
}
