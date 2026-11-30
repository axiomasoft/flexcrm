<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Domain\PatPolicy;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;

final readonly class PersonalAccessTokens
{
    public function __construct(
        private IdentityDatabase $database,
        private IdentityService $identities,
        private MembershipService $memberships,
        private RedisRevocation $redis,
        private RevocationService $revocation,
        private Ed25519AssertionIssuer $assertions,
    ) {}

    public function valid(FlexCrmPersonalAccessToken $token, bool $sanctumValid): bool
    {
        if (!$sanctumValid || $token->revoked_at !== null || $token->expires_at === null
            || $token->expires_at->timestamp <= now()->timestamp || $token->principal_type !== 'api_key') {
            return false;
        }
        try {
            PatPolicy::abilities($token->abilities);
            $db = $this->database->connection();
            $identity = $this->identities->active($db)->where('id', $token->tokenable_id)->first();
            $membership = $this->memberships->activeAccount($db, $token->tokenable_id, $token->account_id);
            if ($identity === null || (int) $membership->account_revocation_epoch !== (int) $token->issued_account_epoch) {
                return false;
            }
            $this->redis->verify([
                'rev:pat:'.$token->id => 0,
                'rev:global:'.$identity->id => (int) $identity->global_revocation_epoch,
                'rev:acc:'.$token->account_id.':'.$identity->id => (int) $membership->account_revocation_epoch,
            ]);

            return true;
        } catch (IdentityProblem $error) {
            if ($error->status === 503) {
                throw $error;
            }

            return false;
        }
    }

    /** Company, role and abilities must be authorized by the tenant caller before issuance. */
    public function issue(string $identity, string $account, string $company, string $role, string $name, array $abilities, int $ttl): array
    {
        $token = 'flx_pat_'.bin2hex(random_bytes(32));
        $abilities = PatPolicy::abilities($abilities);
        $ttl = PatPolicy::ttl($ttl);

        return $this->database->transaction(function (Connection $db) use ($identity, $account, $company, $role, $name, $abilities, $ttl, $token): array {
            $this->identities->lock($db, $identity);
            $membership = $this->memberships->activeAccount($db, $identity, $account);
            $id = UuidV7::generate();
            $created = now();
            $expires = $created->copy()->addSeconds($ttl);
            $db->table('identity.cp_identities_pat')->insert([
                'id' => $id, 'tokenable_id' => $identity, 'tokenable_type' => Identity::class,
                'account_id' => $account, 'company_id' => $company, 'active_role_id' => $role,
                'issued_account_epoch' => $membership->account_revocation_epoch,
                'name' => $name, 'token' => hash('sha256', $token), 'abilities' => json_encode($abilities, JSON_THROW_ON_ERROR),
                'created_at' => $created, 'expires_at' => $expires,
            ]);

            return [
                'token_id' => $id, 'token' => $token, 'principal_type' => 'api_key', 'account_id' => $account,
                'company_id' => $company, 'active_role_id' => $role, 'abilities' => $abilities, 'expires_at' => $expires->toIso8601String(),
            ];
        });
    }

    public function list(string $identity, string $account): array
    {
        $rows = $this->database->connection()->table('identity.cp_identities_pat')
            ->where('tokenable_id', $identity)->where('account_id', $account)->orderBy('id')->limit(200)
            ->get(['id as token_id', 'name', 'principal_type', 'account_id', 'company_id', 'active_role_id',
                'abilities', 'expires_at', 'revoked_at', 'last_used_at']);

        return $rows->map(static function (object $row): array {
            $result = (array) $row;
            $result['abilities'] = json_decode($row->abilities, true, flags: JSON_THROW_ON_ERROR);
            foreach (['expires_at', 'revoked_at', 'last_used_at'] as $field) {
                $result[$field] = $result[$field] === null ? null : Carbon::parse($result[$field])->toIso8601String();
            }

            return $result;
        })->all();
    }

    public function mint(string $identity, string $account, string $id, array $key): array
    {
        return $this->database->transaction(function (Connection $db) use ($identity, $account, $id, $key): array {
            $principal = $this->identities->lock($db, $identity);
            $token = $db->table('identity.cp_identities_pat')->where('id', $id)->where('tokenable_id', $identity)
                ->where('account_id', $account)->whereNull('revoked_at')->where('expires_at', '>', now())->first()
                ?? throw new IdentityProblem('unauthenticated', 401);
            $membership = $this->memberships->activeAccount($db, $identity, $account);
            if ((int) $token->issued_account_epoch !== (int) $membership->account_revocation_epoch) {
                throw new IdentityProblem('identity_revoked', 401);
            }
            $assertion = $this->assertions->issue(
                $key, $identity, $account, (int) $principal->global_revocation_epoch,
                (int) $membership->account_revocation_epoch, (int) $membership->policy_epoch, now()->timestamp,
                ['pat_id' => $id, 'company_id' => $token->company_id, 'active_role_id' => $token->active_role_id,
                    'abilities' => PatPolicy::abilities(json_decode($token->abilities, true, flags: JSON_THROW_ON_ERROR))],
            );

            return ['account_id' => $account, 'assertion' => $assertion, 'expires_in' => Ed25519AssertionIssuer::TTL];
        });
    }

    public function revoke(string $identity, string $account, string $id, ?string $trace = null): void
    {
        $this->database->transaction(function (Connection $db) use ($identity, $account, $id, $trace): void {
            $principal = $this->identities->lock($db, $identity);
            $changed = $db->table('identity.cp_identities_pat')->where('id', $id)->where('tokenable_id', $identity)
                ->where('account_id', $account)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            if ($changed === 1) {
                $this->revocation->token($db, $identity, $account, $id, (int) $principal->global_revocation_epoch, $trace);
            }
        });
    }
}
