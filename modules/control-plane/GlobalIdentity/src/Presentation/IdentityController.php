<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Presentation;

use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Contracts\PatAuthorization;
use FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor;
use FlexCrm\Modules\GlobalIdentity\Domain\Identifier;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Domain\PatPolicy;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\FlexCrmPersonalAccessToken;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityAuthBindings;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityDatabase;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityHttpErrors;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\InvitationService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\MembershipService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\PersonalAccessTokens;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\RestCommands;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\RevocationService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\SessionService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentityController
{
    private const ID_RULE = 'regex:'.Identifier::UUID_V7;

    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private MembershipService $memberships,
        private SessionService $sessions,
        private RevocationService $revocation,
        private InvitationService $invitations,
        private PersonalAccessTokens $tokens,
        private RestCommands $commands,
        private Ed25519AssertionIssuer $assertions,
    ) {}

    public function refresh(Request $request): Response
    {
        $input = $request->validate(['refresh_token' => 'required|string|max:128']);

        return response()->json($this->sessions->rotate($input['refresh_token']));
    }

    public function logout(Request $request): Response
    {
        $session = $request->attributes->get('idp.session');
        $pat = $request->attributes->get('idp.pat');
        if ($session !== null) {
            $this->sessions->logout($this->actor($request), $session->id);
        } elseif ($pat instanceof FlexCrmPersonalAccessToken) {
            $this->tokens->revoke($this->actor($request), $pat->account_id, $pat->id);
        } else {
            throw new IdentityProblem('session_required', 403);
        }
        IdentityAuthBindings::clearSession($request);

        return response()->noContent();
    }

    public function logoutAll(Request $request): Response
    {
        $input = $request->validate(['include_tokens' => 'sometimes|boolean']);
        $pat = $request->attributes->get('idp.pat');
        $claims = $request->attributes->get('idp.assertion');
        if (($pat !== null && !$pat->can('identity.logout_all'))
            || (isset($claims['pat_id']) && !in_array('identity.logout_all', $claims['abilities'] ?? [], true))
            || isset($claims['impersonation_grant_id'])) {
            throw new IdentityProblem('ability_required', 403);
        }
        $this->revocation->logoutAll($this->actor($request), (bool) ($input['include_tokens'] ?? false));
        IdentityAuthBindings::clearSession($request);

        return response()->noContent();
    }

    public function me(Request $request): Response
    {
        $pat = $request->attributes->get('idp.pat');
        $claims = $request->attributes->get('idp.assertion');
        $session = $request->attributes->get('idp.session');
        if (($pat !== null && !$pat->can('identity.me')) || (isset($claims['pat_id']) && !in_array('identity.me', $claims['abilities'] ?? [], true))) {
            throw new IdentityProblem('ability_required', 403);
        }

        return response()->json($this->identities->profile($this->actor($request)) + [
            'account_id' => $request->attributes->get('idp.account'),
            'company_id' => $pat?->company_id ?? $claims['company_id'] ?? $session?->active_company_id,
            'active_role_id' => $pat?->active_role_id ?? $claims['active_role_id'] ?? null,
            'session_epoch' => isset($session->issued_global_epoch) ? (int) $session->issued_global_epoch : ($claims['rev_epoch'] ?? null),
        ]);
    }

    public function accounts(Request $request): Response
    {
        return response()->json(['accounts' => $this->memberships->accounts($this->actor($request))]);
    }

    public function switchAccount(Request $request): Response
    {
        $input = $request->validate(['account_id' => ['required', self::ID_RULE], 'company_id' => ['sometimes', 'nullable', self::ID_RULE]]);
        $actor = $this->actor($request);
        $idempotencyKey = $this->idempotencyKey($request);
        $session = $request->attributes->get('idp.session')->id;
        $this->memberships->activeAccount($this->database->connection(), $actor, $input['account_id']);
        try {
            $signing = $this->assertions->prepare();
        } catch (\Throwable) {
            throw new IdentityProblem('identity_proof_unavailable', 503);
        }
        [$result, $replayed] = $this->commands->execute($actor, 'switch-account:'.$session, $idempotencyKey, $input,
            fn (): array => $this->sessions->switchAccount($actor, $session, $input['account_id'], $input['company_id'] ?? null, $signing)
                + ['replay_until' => now()->timestamp + Ed25519AssertionIssuer::TTL]);

        return $this->result($result, $replayed);
    }

    public function switchRole(): Response
    {
        return IdentityHttpErrors::problem('tenant_role_switch_required', 403);
    }

    public function updateProfile(Request $request): Response
    {
        $input = $request->validate([
            'full_name' => 'sometimes|required|string|max:200', 'phone' => 'sometimes|nullable|string|max:64',
            'locale' => 'sometimes|required|string|max:24', 'timezone' => 'sometimes|required|string|max:64|timezone',
        ]);
        if ($input === []) {
            throw new IdentityProblem('validation_failed', 422);
        }
        [$result, $replayed] = $this->commands->execute($this->actor($request), 'update-profile', $this->idempotencyKey($request),
            $input, fn (): array => $this->identities->updateProfile($this->actor($request), $input));

        return $this->result($result, $replayed);
    }

    public function acceptInvitation(Request $request): Response
    {
        $input = $request->validate(['invitation_token' => 'required|string|max:8192']);
        $key = $this->idempotencyKey($request);
        if (!app()->bound(TenantInvitationAcceptor::class)) {
            throw new IdentityProblem('tenant_invitation_unavailable', 503);
        }

        return response()->json($this->invitations->accept($this->actor($request), $input['invitation_token'],
            app(TenantInvitationAcceptor::class), $key));
    }

    public function listTokens(Request $request): Response
    {
        return response()->json(['tokens' => $this->tokens->list($this->actor($request), $this->account($request))]);
    }

    public function issueToken(Request $request): Response
    {
        $input = $request->validate(['company_id' => ['required', self::ID_RULE], 'active_role_id' => ['required', self::ID_RULE], 'name' => 'required|string|max:100']);
        $actor = $this->actor($request);
        $account = $this->account($request);
        $key = $this->idempotencyKey($request);
        $abilities = PatPolicy::abilities($request->input('abilities'));
        $ttl = PatPolicy::ttl($request->exists('ttl_seconds') ? $request->input('ttl_seconds') : PatPolicy::DEFAULT_TTL);
        if (!app()->bound(PatAuthorization::class)) {
            throw new IdentityProblem('tenant_token_authority_unavailable', 503);
        }
        app(PatAuthorization::class)->authorize($actor, $account, $input['company_id'], $input['active_role_id'], $abilities);
        [$result, $replayed] = $this->commands->execute($actor, 'issue-token:'.$account, $key, $input + ['abilities' => $abilities, 'ttl_seconds' => $ttl],
            fn (): array => $this->tokens->issue($actor, $account, $input['company_id'], $input['active_role_id'], $input['name'], $abilities, $ttl));

        return $this->result($result, $replayed, $replayed ? 200 : 201);
    }

    public function revokeToken(Request $request): Response
    {
        $input = $request->validate(['token_id' => ['required', self::ID_RULE]]);
        $actor = $this->actor($request);
        $account = $this->account($request);
        $this->commands->execute($actor, 'revoke-token:'.$account, $this->idempotencyKey($request), $input,
            function () use ($actor, $account, $input): array {
                $this->tokens->revoke($actor, $account, $input['token_id']);

                return [];
            });

        return response()->noContent();
    }

    private function account(Request $request): string
    {
        $account = $request->attributes->get('idp.account');

        return is_string($account) ? $account : throw new IdentityProblem('account_scope_required', 403);
    }

    private function actor(Request $request): string
    {
        return $request->attributes->get('idp.actor');
    }

    private function idempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');

        return is_string($key) && preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $key) === 1
            ? $key : throw new IdentityProblem('invalid_idempotency_key', 422);
    }

    private function result(array $body, bool $replayed, int $status = 200): Response
    {
        return response()->json($body, $status, $replayed ? ['X-FlexCrm-Idempotency-Replayed' => 'true'] : []);
    }
}
