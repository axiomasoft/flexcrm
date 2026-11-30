<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use SensitiveParameter;

final readonly class SessionService
{
    private const CLIENT = 'flexcrm:control-plane-idp';

    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private MembershipService $memberships,
        private RevocationService $revocation,
        private Ed25519AssertionIssuer $assertions,
        private TwoFactorService $mfa,
        private RevocationProof $proof,
    ) {}

    public function challenge(string $identity, int $epoch, string $device, ?string $ip, ?string $code, ?string $recovery): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $epoch, $device, $ip, $code, $recovery): array {
            $user = $this->identities->lock($db, $identity);
            if ((int) $user->global_revocation_epoch !== $epoch || !is_string($user->password_hash)) {
                throw new IdentityProblem('unauthenticated', 401);
            }
            $this->mfa->challenge($db, $user, $code, $recovery);

            return [$user, $this->open($identity, $epoch, $user->password_hash, $ip, $device, true)];
        });
    }

    public function open(string $identity, int $epoch, string $passwordHash, ?string $ip, string $deviceName, bool $mfaVerified = false): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $epoch, $passwordHash, $ip, $deviceName, $mfaVerified): array {
            $principal = $this->identities->lock($db, $identity);
            if ((int) $principal->global_revocation_epoch !== $epoch || !hash_equals($principal->password_hash ?? '', $passwordHash)
                || (bool) $principal->mfa_enabled !== $mfaVerified) {
                throw new IdentityProblem('invalid_credentials', 401);
            }
            $now = now();
            $client = $db->table('identity.cp_oauth_clients')->where('client_id', self::CLIENT);
            $db->table('identity.cp_oauth_clients')->insertOrIgnore(['client_id' => self::CLIENT, 'name' => 'Central IdP SPA']);
            $clientId = $client->where('is_active', true)->value('id')
                ?? throw new IdentityProblem('identity_proof_unavailable', 503);
            $sessionId = UuidV7::generate();
            $device = UuidV7::generate();
            $secret = bin2hex(random_bytes(32));
            $account = $this->memberships->accounts($identity)[0] ?? null;
            $db->table('identity.cp_idp_sessions')->insert([
                'id' => $sessionId, 'identity_id' => $identity, 'device_id' => $device,
                'session_token_hash' => self::digest($secret), 'issued_global_epoch' => $epoch,
                'active_account_id' => $account?->account_id, 'active_company_id' => $account?->last_company_id,
                'ip_address' => $ip, 'user_agent' => $deviceName, 'idle_expires_at' => $now->copy()->addHours(2),
                'absolute_expires_at' => $now->copy()->addDays(30),
            ]);
            $refresh = $this->insertRefresh($db, [
                'token_family_id' => UuidV7::generate(), 'session_id' => $sessionId, 'identity_id' => $identity,
                'oauth_client_id' => $clientId, 'device_id' => $device, 'issued_global_epoch' => $epoch,
                'expires_at' => $now->copy()->addDays(30),
            ]);

            return ['session_id' => $sessionId, 'secret' => $secret, 'refresh_token' => $refresh];
        });
    }

    public function prove(string $identity, string $sessionId, #[SensitiveParameter] string $secret): object
    {
        $this->database->refuseInsideTransaction('identity_proof_unavailable');
        $db = $this->database->connection();
        $row = $this->live($db, $identity, $sessionId)->where('s.session_token_hash', self::digest($secret))->first()
            ?? throw new IdentityProblem('unauthenticated', 401);

        $this->proof->verify(['rev:global:'.$identity => (int) $row->issued_global_epoch]);
        $db->table('identity.cp_idp_sessions')->where('id', $sessionId)->whereNull('revoked_at')->update([
            'last_seen_at' => now(), 'idle_expires_at' => now()->addHours(2),
        ]);

        return $row;
    }

    public function switchAccount(string $identity, string $sessionId, string $account, ?string $company, array $key): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $sessionId, $account, $company, $key): array {
            $principal = $this->identities->lock($db, $identity);
            $this->requireLive($db, $identity, $sessionId);
            $membership = $this->memberships->activeAccount($db, $identity, $account);
            if ($company !== null && $company !== $membership->last_company_id) {
                throw new IdentityProblem('company_scope_unverified', 403);
            }
            $company ??= $membership->last_company_id;
            $db->table('identity.cp_idp_sessions')->where('id', $sessionId)->update([
                'active_account_id' => $account, 'active_company_id' => $company,
            ]);
            $db->table('identity.cp_identity_accounts')->where('account_id', $account)->where('identity_id', $identity)
                ->update(['last_accessed_at' => now()]);

            return $this->assertionResponse($key, $principal, $membership) + ['company_id' => $company];
        });
    }

    public function mint(string $identity, string $sessionId, string $account, array $key): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $sessionId, $account, $key): array {
            $principal = $this->identities->lock($db, $identity);
            $this->requireLive($db, $identity, $sessionId);

            return $this->assertionResponse($key, $principal, $this->memberships->activeAccount($db, $identity, $account));
        });
    }

    public function rotate(#[SensitiveParameter] string $token): array
    {
        $this->database->refuseInsideTransaction('identity_proof_unavailable');
        if (preg_match('/\Aflx_refresh_[a-f0-9]{64}\z/', $token) !== 1) {
            throw self::invalidRefresh();
        }
        $digest = self::digest($token);
        $lookup = $this->database->connection()->table('identity.cp_refresh_tokens')->where('token_hash', $digest)->first(['identity_id']);
        if ($lookup === null) {
            throw self::invalidRefresh();
        }
        // Process reuse even when signing is unavailable. Only the rotation branch needs a signer.
        try {
            $key = $this->assertions->prepare();
        } catch (\Throwable) {
            $key = null;
        }
        $identity = $lookup->identity_id;
        $result = $this->database->transaction(function (Connection $db) use ($identity, $digest, $key): ?array {
            $principal = $this->identities->lock($db, $identity);
            $tokens = $db->table('identity.cp_refresh_tokens')->where('token_hash', $digest);
            $row = $tokens->first() ?? throw self::invalidRefresh();
            if (strtotime($row->expires_at) <= now()->timestamp) {
                throw self::invalidRefresh();
            }
            if ($row->rotated_at !== null) {
                $family = $db->table('identity.cp_refresh_tokens')->where('identity_id', $identity)
                    ->where('token_family_id', $row->token_family_id);
                if (!(clone $family)->whereNotNull('reuse_detected_at')->exists()) {
                    $tokens->update(['reuse_detected_at' => now()]);
                    $this->revocation->global($db, $identity, 'token_reuse_detected');
                }

                return null;
            }
            if ($row->revoked_at !== null || (int) $row->issued_global_epoch !== (int) $principal->global_revocation_epoch) {
                throw self::invalidRefresh();
            }
            $session = $this->requireLive($db, $identity, $row->session_id);
            $response = [];
            if ($session->active_account_id !== null) {
                $membership = $this->memberships->activeAccount($db, $identity, $session->active_account_id);
                $response = $this->assertionResponse($key ?? throw new IdentityProblem('identity_proof_unavailable', 503), $principal, $membership);
            }
            $tokens->update(['rotated_at' => now()]);
            $next = $this->insertRefresh($db, [
                'token_family_id' => $row->token_family_id, 'session_id' => $row->session_id, 'identity_id' => $identity,
                'oauth_client_id' => $row->oauth_client_id, 'device_id' => $row->device_id,
                'issued_global_epoch' => $row->issued_global_epoch, 'expires_at' => $row->expires_at, 'parent_token_id' => $row->id,
            ]);

            return ['refresh_token' => $next] + $response;
        });

        return $result ?? throw new IdentityProblem('token_reuse_detected', 401);
    }

    public function logout(string $identity, string $sessionId): void
    {
        $this->database->transaction(function (Connection $db) use ($identity, $sessionId): void {
            $this->identities->lock($db, $identity);
            $db->table('identity.cp_idp_sessions')->where('identity_id', $identity)->where('id', $sessionId)
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $db->table('identity.cp_refresh_tokens')->where('identity_id', $identity)->where('session_id', $sessionId)
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        });
    }

    private function requireLive(Connection $db, string $identity, string $sessionId): object
    {
        return $this->live($db, $identity, $sessionId)->first() ?? throw new IdentityProblem('unauthenticated', 401);
    }

    private function live(Connection $db, string $identity, string $sessionId): Builder
    {
        $now = now();

        return $db->table('identity.cp_idp_sessions as s')->join('identity.cp_identities as i', 'i.id', '=', 's.identity_id')
            ->select('s.*')->where('s.id', $sessionId)->where('s.identity_id', $identity)
            ->whereNull('s.revoked_at')->whereNull('i.deleted_at')->where('i.status', 'active')
            ->whereColumn('s.issued_global_epoch', 'i.global_revocation_epoch')
            ->where('s.idle_expires_at', '>', $now)->where('s.absolute_expires_at', '>', $now);
    }

    private function assertionResponse(array $key, object $identity, object $membership): array
    {
        return [
            'account_id' => $membership->account_id, 'expires_in' => Ed25519AssertionIssuer::TTL,
            'assertion' => $this->assertions->issue($key, $identity->id, $membership->account_id,
                (int) $identity->global_revocation_epoch, (int) $membership->account_revocation_epoch,
                (int) $membership->policy_epoch, now()->timestamp),
        ];
    }

    private function insertRefresh(Connection $db, array $values): string
    {
        $token = 'flx_refresh_'.bin2hex(random_bytes(32));
        $db->table('identity.cp_refresh_tokens')->insert(['token_hash' => self::digest($token)] + $values);

        return $token;
    }

    private static function digest(#[SensitiveParameter] string $value): string
    {
        // PostgreSQL bytea hex input avoids passing binary NUL through PDO.
        return '\\x'.hash('sha256', $value);
    }

    private static function invalidRefresh(): IdentityProblem
    {
        return new IdentityProblem('invalid_refresh_token', 401);
    }
}
