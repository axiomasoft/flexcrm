<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use Closure;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\ProveSessionAction;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Services\AssertionAdmissionService;
use FlexCrm\Modules\GlobalIdentity\Domain\Identifier;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\FlexCrmPersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthenticateIdentity
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private ProveSessionAction $proveSession,
        private AssertionAdmissionService $assertions,
    ) {}

    public function handle(Request $request, Closure $next, string $mode = 'session'): Response
    {
        $this->transactions->verifyConnection();
        $user = Auth::guard('sanctum')->user();
        $token = $user?->currentAccessToken();
        if ($token instanceof FlexCrmPersonalAccessToken) {
            if ($mode === 'role-switch') {
                throw new IdentityProblem('role_switch_forbidden_for_api_key', 403);
            }
            if ($mode !== 'any') {
                throw new IdentityProblem('session_required', 403);
            }
            $request->attributes->set('idp.actor', (string) $user->getAuthIdentifier());
            $request->attributes->set('idp.pat', $token);
            $request->attributes->set('idp.account', $token->account_id);
            $request->attributes->set('idp.role', $token->active_role_id);

            return $next($request);
        }
        if ($user !== null && $request->hasSession()) {
            $session = $request->session()->get('idp.device');
            if (!is_array($session) || !Identifier::valid($session['id'] ?? null) || !is_string($session['secret'] ?? null)) {
                throw new IdentityProblem('unauthenticated', 401);
            }
            $actor = (string) $user->getAuthIdentifier();
            $row = $this->proveSession->execute($actor, $session['id'], $session['secret']);
            $request->attributes->set('idp.actor', $actor);
            $request->attributes->set('idp.account', $row->active_account_id);
            $request->attributes->set('idp.session', $row);

            return $next($request);
        }
        $bearer = $request->bearerToken();
        $audience = $request->header('X-Account-Id');
        if ($mode === 'any' && is_string($bearer) && str_contains($bearer, '.') && Identifier::valid($audience)) {
            $claims = $this->assertions->prove($bearer, $audience);
            $request->attributes->set('idp.actor', $claims['sub']);
            $request->attributes->set('idp.account', $audience);
            $request->attributes->set('idp.assertion', $claims);
            $request->attributes->set('idp.role', $claims['active_role_id'] ?? null);

            return $next($request);
        }

        throw new IdentityProblem('unauthenticated', 401);
    }
}
