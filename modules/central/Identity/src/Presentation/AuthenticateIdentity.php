<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Presentation;

use Closure;
use FlexCrm\Modules\Identity\Application\Actions\ProveSessionAction;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\AssertionAdmissionService;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\FlexCrmPersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthenticateIdentity
{
    public function __construct(
        private TransactionManager $transactions,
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
                throw IdentityProblems::forCode('role_switch_forbidden_for_api_key', 403);
            }
            if ($mode !== 'any') {
                throw IdentityProblems::forCode('session_required', 403);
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
                throw IdentityProblems::forCode('unauthenticated', 401);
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

        throw IdentityProblems::forCode('unauthenticated', 401);
    }
}
