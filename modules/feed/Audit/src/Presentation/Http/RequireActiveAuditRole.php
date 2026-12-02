<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Presentation\Http;

use Closure;
use FlexCrm\Modules\Audit\Domain\ActiveAuditRole;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditRoleProofResolver;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Exchanges the access authority's short-lived role proof for a tenant-bound request attribute. */
final readonly class RequireActiveAuditRole
{
    public function __construct(private PgAuditRoleProofResolver $resolver) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $role = $this->resolver->resolve($request->bearerToken() ?? '');
        } catch (InvalidArgumentException) {
            abort(403);
        } catch (Throwable) {
            abort(503, 'The current audit role could not be verified.');
        }
        $request->attributes->set(ActiveAuditRole::class, $role);

        return $next($request);
    }
}
