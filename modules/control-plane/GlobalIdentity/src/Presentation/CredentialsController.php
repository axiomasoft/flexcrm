<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityAuthBindings;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Identity;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\MembershipService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\PasswordResets;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\SessionService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final readonly class CredentialsController
{
    private const DUMMY_PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=1$dzdZb3Bmck1tRnlCNUNTeQ$F3XGMZmDwDx62O9mZUlDIxTERpq5TWYqfkiASe74Eo0';

    public function __construct(
        private IdentityService $identities,
        private MembershipService $memberships,
        private SessionService $sessions,
        private TwoFactorService $mfa,
        private PasswordResets $resets,
    ) {}

    public function login(Request $request): Response
    {
        $input = $request->validate(['email' => 'required|string|email|max:254', 'password' => 'required|string|max:1024', 'device_name' => 'required|string|max:200']);
        if (Auth::guard('web')->check()) {
            throw new IdentityProblem('already_authenticated', 409);
        }
        $user = $this->identities->findByEmail($input['email']);
        $hash = $user->password_hash ?? self::DUMMY_PASSWORD_HASH;
        if (!password_verify($input['password'], $hash) || !isset($user->password_hash) || password_get_info($hash)['algoName'] !== 'argon2id') {
            throw new IdentityProblem('invalid_credentials', 401);
        }
        $request->session()->regenerate(true);
        $request->session()->forget('idp.pending_mfa');
        if ($user->mfa_enabled) {
            $request->session()->put('idp.pending_mfa', [
                'identity' => $user->id, 'epoch' => (int) $user->global_revocation_epoch, 'email' => $user->email_normalized,
                'device' => $input['device_name'], 'expires' => now()->timestamp + 300,
            ]);

            return response()->json(['two_factor' => true]);
        }

        return $this->completeLogin($request, $user, $this->sessions->open($user->id, (int) $user->global_revocation_epoch,
            $hash, $request->ip(), $input['device_name']));
    }

    public function challenge(Request $request): Response
    {
        [$code, $recovery] = $this->challengeInput($request);
        $pending = $request->session()->get('idp.pending_mfa');
        if (!is_array($pending) || $pending['expires'] <= now()->timestamp || Auth::guard('web')->check()) {
            throw new IdentityProblem('unauthenticated', 401);
        }
        [$user, $session] = $this->sessions->challenge($pending['identity'], $pending['epoch'], $pending['device'],
            $request->ip(), $code, $recovery);

        return $this->completeLogin($request, $user, $session);
    }

    public function enroll(Request $request): Response
    {
        $input = $request->validate(['password' => 'required|string|max:1024', 'code' => 'sometimes|required|string|digits:6']);

        return response()->json($this->mfa->enroll($request->attributes->get('idp.actor'), $input['password'], $input['code'] ?? null));
    }

    public function disableMfa(Request $request): Response
    {
        $input = $request->validate(['password' => 'required|string|max:1024']);
        [$code, $recovery] = $this->challengeInput($request, optional: true);
        $this->mfa->disable($request->attributes->get('idp.actor'), $input['password'], $code, $recovery);

        return response()->noContent();
    }

    public function forgot(Request $request): Response
    {
        $email = $request->input('email');
        $this->resets->request(is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '');

        return response()->json(['status' => 'accepted']);
    }

    public function reset(Request $request): Response
    {
        $input = $request->validate([
            'email' => 'required|string|email|max:254', 'token' => 'required|string|max:120',
            'password' => 'required|string|min:12|max:1024|confirmed',
        ]);
        $this->resets->redeem($input['email'], $input['token'], $input['password']);
        IdentityAuthBindings::clearSession($request);

        return response()->json(['status' => 'password_reset']);
    }

    public function updatePassword(Request $request): Response
    {
        $input = $request->validate([
            'current_password' => 'required|string|max:1024', 'password' => 'required|string|min:12|max:1024|confirmed',
        ]);
        $this->resets->change($request->attributes->get('idp.actor'), $input['current_password'], $input['password']);
        IdentityAuthBindings::clearSession($request);

        return response()->noContent();
    }

    private function completeLogin(Request $request, object $row, array $session): Response
    {
        $identity = (new Identity())->newFromBuilder((array) $row);
        Auth::guard('web')->login($identity);
        $request->session()->forget('idp.pending_mfa');
        $request->session()->regenerateToken();
        $request->session()->put('idp.device', ['id' => $session['session_id'], 'secret' => $session['secret']]);

        return response()->json([
            'identity_id' => $row->id, 'refresh_token' => $session['refresh_token'], 'accounts' => $this->memberships->accounts($row->id),
        ]);
    }

    private function challengeInput(Request $request, bool $optional = false): array
    {
        $input = $request->validate(['code' => 'sometimes|required|string|digits:6', 'recovery_code' => 'sometimes|required|string|size:32']);
        if (count($input) > 1 || (!$optional && $input === [])) {
            throw new IdentityProblem('validation_failed', 422);
        }

        return [$input['code'] ?? null, $input['recovery_code'] ?? null];
    }
}
