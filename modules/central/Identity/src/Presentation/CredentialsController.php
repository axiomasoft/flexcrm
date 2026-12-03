<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Presentation;

use FlexCrm\Modules\Identity\Application\Actions\ChallengeSessionAction;
use FlexCrm\Modules\Identity\Application\Actions\ChangePasswordAction;
use FlexCrm\Modules\Identity\Application\Actions\DisableTwoFactorAction;
use FlexCrm\Modules\Identity\Application\Actions\EnrollTwoFactorAction;
use FlexCrm\Modules\Identity\Application\Actions\ListAccountsAction;
use FlexCrm\Modules\Identity\Application\Actions\OpenSessionAction;
use FlexCrm\Modules\Identity\Application\Actions\RedeemPasswordResetAction;
use FlexCrm\Modules\Identity\Application\Actions\RequestPasswordResetAction;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\PasswordHasher;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Infrastructure\Identity;
use FlexCrm\Modules\Identity\Infrastructure\IdentityAuthBindings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final readonly class CredentialsController
{
    private const DUMMY_PASSWORD_HASH = '$argon2id$v=19$m=65536,t=4,p=1$dzdZb3Bmck1tRnlCNUNTeQ$F3XGMZmDwDx62O9mZUlDIxTERpq5TWYqfkiASe74Eo0';

    public function __construct(
        private IdentityRepository $identities,
        private PasswordHasher $hasher,
        private Clock $clock,
        private ListAccountsAction $listAccounts,
        private OpenSessionAction $openSession,
        private ChallengeSessionAction $challengeSession,
        private EnrollTwoFactorAction $enrollTwoFactor,
        private DisableTwoFactorAction $disableTwoFactor,
        private RequestPasswordResetAction $requestReset,
        private RedeemPasswordResetAction $redeemReset,
        private ChangePasswordAction $changePassword,
    ) {}

    public function login(Request $request): Response
    {
        $input = $request->validate(['email' => 'required|string|email|max:254', 'password' => 'required|string|max:1024', 'device_name' => 'required|string|max:200']);
        if (Auth::guard('web')->check()) {
            throw IdentityProblems::forCode('already_authenticated', 409);
        }
        $user = $this->identities->findActiveByEmail($input['email']);
        $hash = $user->password_hash ?? self::DUMMY_PASSWORD_HASH;
        if (!$this->hasher->verify($input['password'], $hash) || !isset($user->password_hash) || !$this->hasher->isArgon2id($hash)) {
            throw IdentityProblems::forCode('invalid_credentials', 401);
        }
        $request->session()->regenerate(true);
        $request->session()->forget('idp.pending_mfa');
        if ($user->mfa_enabled) {
            $request->session()->put('idp.pending_mfa', [
                'identity' => $user->id, 'epoch' => (int) $user->global_revocation_epoch, 'email' => $user->email_normalized,
                'device' => $input['device_name'], 'expires' => $this->clock->timestamp() + 300,
            ]);

            return response()->json(['two_factor' => true]);
        }

        return $this->completeLogin($request, $user, $this->openSession->execute($user->id, (int) $user->global_revocation_epoch,
            $hash, $request->ip(), $input['device_name']));
    }

    public function challenge(Request $request): Response
    {
        [$code, $recovery] = $this->challengeInput($request);
        $pending = $request->session()->get('idp.pending_mfa');
        if (!is_array($pending) || $pending['expires'] <= $this->clock->timestamp() || Auth::guard('web')->check()) {
            throw IdentityProblems::forCode('unauthenticated', 401);
        }
        [$user, $session] = $this->challengeSession->execute($pending['identity'], $pending['epoch'], $pending['device'],
            $request->ip(), $code, $recovery);

        return $this->completeLogin($request, $user, $session);
    }

    public function enroll(Request $request): Response
    {
        $input = $request->validate(['password' => 'required|string|max:1024', 'code' => 'sometimes|required|string|digits:6']);

        return response()->json($this->enrollTwoFactor->execute($request->attributes->get('idp.actor'), $input['password'], $input['code'] ?? null));
    }

    public function disableMfa(Request $request): Response
    {
        $input = $request->validate(['password' => 'required|string|max:1024']);
        [$code, $recovery] = $this->challengeInput($request, optional: true);
        $this->disableTwoFactor->execute($request->attributes->get('idp.actor'), $input['password'], $code, $recovery);
        IdentityAuthBindings::clearSession($request);

        return response()->noContent();
    }

    public function forgot(Request $request): Response
    {
        $email = $request->input('email');
        $this->requestReset->execute(is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '');

        return response()->json(['status' => 'accepted']);
    }

    public function reset(Request $request): Response
    {
        $input = $request->validate([
            'email' => 'required|string|email|max:254', 'token' => 'required|string|max:120',
            'password' => 'required|string|min:12|max:1024|confirmed',
        ]);
        $this->redeemReset->execute($input['email'], $input['token'], $input['password']);
        IdentityAuthBindings::clearSession($request);

        return response()->json(['status' => 'password_reset']);
    }

    public function updatePassword(Request $request): Response
    {
        $input = $request->validate([
            'current_password' => 'required|string|max:1024', 'password' => 'required|string|min:12|max:1024|confirmed',
        ]);
        $this->changePassword->execute($request->attributes->get('idp.actor'), $input['current_password'], $input['password']);
        IdentityAuthBindings::clearSession($request);

        return response()->noContent();
    }

    private function completeLogin(Request $request, object $row, array $session): Response
    {
        $request->session()->regenerate(true);
        $identity = (new Identity())->newFromBuilder((array) $row);
        Auth::guard('web')->login($identity);
        $request->session()->forget('idp.pending_mfa');
        $request->session()->regenerateToken();
        $request->session()->put('idp.device', ['id' => $session['session_id'], 'secret' => $session['secret']]);

        return response()->json([
            'identity_id' => $row->id, 'refresh_token' => $session['refresh_token'], 'accounts' => $this->listAccounts->execute($row->id),
        ]);
    }

    private function challengeInput(Request $request, bool $optional = false): array
    {
        $input = $request->validate(['code' => 'sometimes|required|string|digits:6', 'recovery_code' => 'sometimes|required|string|size:32']);
        if (count($input) > 1 || (!$optional && $input === [])) {
            throw IdentityProblems::forCode('validation_failed', 422);
        }

        return [$input['code'] ?? null, $input['recovery_code'] ?? null];
    }
}
