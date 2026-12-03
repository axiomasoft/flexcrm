<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexChassis\Wire\Server\WireCall;
use FlexCrm\Modules\Identity\Domain\Identifier;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexCrm\Modules\Identity\Domain\PatPolicy;

final readonly class IdentityWireOperations
{
    private const REQUEST_FIELDS = [
        'revoke-membership' => ['identity_id', 'reason', 'revoked_by_identity_id'],
        'issue-invitation' => ['company_id', 'delivery_email', 'target_role_id', 'invited_by_identity_id', 'expires_in_seconds'],
        'mint-assertion' => ['session_id', 'pat_id'],
        'fetch-profile' => ['identity_id', 'min_profile_version'],
        'list-tokens' => [],
        'issue-token' => ['company_id', 'active_role_id', 'name', 'abilities', 'ttl_seconds'],
        'revoke-token' => ['token_id'],
    ];

    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private MembershipService $memberships,
        private SessionService $sessions,
        private PersonalAccessTokens $tokens,
        private InvitationService $invitations,
    ) {}

    public function payload(string $operation, object $payload): array
    {
        $fields = get_object_vars($payload);
        if (array_diff(array_keys($fields), ['account_id', ...self::REQUEST_FIELDS[$operation]]) !== []) {
            throw IdentityProblems::forCode('validation_failed', 422);
        }

        return $fields;
    }

    public function execute(string $slug, string $account, WireCall $call, array $data, ?array $key): array
    {
        $actor = $call->context->actorId;
        if (!is_string($actor) || !Identifier::valid($actor)) {
            throw IdentityProblems::forCode('unauthenticated', 401);
        }

        return match ($slug) {
            'revoke-membership' => $this->memberships->revoke(self::id($data, 'identity_id'), $account,
                $this->reason($data), $this->actorTrace($data, 'revoked_by_identity_id', $call)),
            'issue-invitation' => $this->invitations->issue($account, $this->company($data, $call), self::id($data, 'target_role_id'),
                $this->actor($data, 'invited_by_identity_id', $call), $this->email($data), $this->invitationTtl($data),
                $key ?? throw IdentityProblems::forCode('identity_proof_unavailable', 503)),
            'mint-assertion' => $this->mint($data, $actor, $account,
                $key ?? throw IdentityProblems::forCode('identity_proof_unavailable', 503)),
            'fetch-profile' => $this->profile(self::id($data, 'identity_id'), $account, $data),
            'list-tokens' => ['tokens' => $this->tokens->list($actor, $account)],
            'issue-token' => $this->tokens->issue($actor, $account, $this->company($data, $call), $this->role($data, $call),
                $this->name($data), PatPolicy::abilities($data['abilities'] ?? null),
                PatPolicy::ttl(array_key_exists('ttl_seconds', $data) ? $data['ttl_seconds'] : PatPolicy::DEFAULT_TTL)),
            'revoke-token' => $this->revokeToken($actor, $account, self::id($data, 'token_id'), $call->traceparent),
        };
    }

    private function mint(array $data, string $identity, string $account, array $key): array
    {
        if (array_key_exists('pat_id', $data) === array_key_exists('session_id', $data)) {
            throw IdentityProblems::forCode('validation_failed', 422);
        }

        return isset($data['pat_id'])
            ? $this->tokens->mint($identity, $account, self::id($data, 'pat_id'), $key)
            : $this->sessions->mint($identity, self::id($data, 'session_id'), $account, $key);
    }

    private function profile(string $identity, string $account, array $input): array
    {
        $this->memberships->activeAccount($this->database->connection(), $identity, $account);
        $profile = $this->identities->profile($identity);
        $minimum = array_key_exists('min_profile_version', $input) ? $input['min_profile_version'] : 1;
        if (!is_int($minimum) || $minimum < 1) {
            throw IdentityProblems::forCode('validation_failed', 422);
        }
        if ($profile['profile_version'] < $minimum) {
            throw IdentityProblems::forCode('profile_version_unavailable', 409);
        }

        return $profile;
    }

    private function revokeToken(string $identity, string $account, string $token, string $trace): array
    {
        $this->tokens->revoke($identity, $account, $token, $trace);

        return ['token_id' => $token];
    }

    private static function id(array $payload, string $field): string
    {
        $id = $payload[$field] ?? null;

        return Identifier::valid($id) ? $id : throw IdentityProblems::forCode('validation_failed', 422);
    }

    private function actor(array $data, string $field, WireCall $call): string
    {
        $actor = self::id($data, $field);

        return $actor === $call->context->actorId ? $actor : throw IdentityProblems::forCode('identity_scope_mismatch', 403);
    }

    private function actorTrace(array $data, string $field, WireCall $call): string
    {
        $this->actor($data, $field, $call);

        return $call->traceparent;
    }

    private function company(array $data, WireCall $call): string
    {
        $id = self::id($data, 'company_id');

        return $id === $call->context->companyId ? $id : throw IdentityProblems::forCode('identity_scope_mismatch', 403);
    }

    private function role(array $data, WireCall $call): string
    {
        $id = self::id($data, 'active_role_id');

        return $id === $call->context->activeRoleId ? $id : throw IdentityProblems::forCode('identity_scope_mismatch', 403);
    }

    private function reason(array $input): string
    {
        $value = $input['reason'] ?? null;

        return is_string($value) && in_array($value, ['member_removed', 'membership_revoked', 'security', 'offboarding'], true)
            ? $value : throw IdentityProblems::forCode('validation_failed', 422);
    }

    private function email(array $input): string
    {
        $email = $input['delivery_email'] ?? null;

        return is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? $email : throw IdentityProblems::forCode('validation_failed', 422);
    }

    private function invitationTtl(array $input): int
    {
        $ttl = $input['expires_in_seconds'] ?? null;

        return is_int($ttl) && $ttl >= 1 && $ttl <= 2147483647 ? $ttl : throw IdentityProblems::forCode('validation_failed', 422);
    }

    private function name(array $input): string
    {
        $name = $input['name'] ?? null;

        return is_string($name) && trim($name) !== '' && strlen($name) <= 100 ? $name : throw IdentityProblems::forCode('validation_failed', 422);
    }
}
