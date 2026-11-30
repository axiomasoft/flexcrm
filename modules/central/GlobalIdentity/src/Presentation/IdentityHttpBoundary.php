<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use Closure;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Presentation\Http\IdentityHttpErrors;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentityHttpBoundary
{
    public function __construct(
        private EnsureFrontendRequestsAreStateful $stateful,
        private RevocationProof $online,
        private TransactionManagerPort $transactions,
    ) {}

    public function handle(Request $request, Closure $next, string $mode = 'spa'): Response
    {
        $origin = $request->headers->get('Origin');
        if ($origin !== null && !in_array($origin, config('cors.allowed_origins', []), true)) {
            return IdentityHttpErrors::problem('origin_not_allowed', 403);
        }
        $this->transactions->refuseInsideTransaction('identity_proof_unavailable');
        $response = $this->stateful->handle($request, function (Request $request) use ($next, $mode): Response {
            if ($mode === 'spa' && !$request->hasSession()) {
                return IdentityHttpErrors::problem('stateful_spa_required', 403);
            }

            $this->online->verify([]);

            return $next($request);
        });
        if ($response->getStatusCode() === 503 || $request->attributes->get('idp.clear_session_cookie') === true) {
            $response->headers->clearCookie((string) config('session.cookie'), '/', config('session.domain'), true, true, 'lax');
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
