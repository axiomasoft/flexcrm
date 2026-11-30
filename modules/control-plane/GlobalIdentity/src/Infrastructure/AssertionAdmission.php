<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use Illuminate\Database\Connection;

final readonly class AssertionAdmission
{
    public function __construct(
        private Ed25519AssertionIssuer $assertions,
        private IdentityDatabase $database,
        private IdentityService $identities,
        private MembershipService $memberships,
    ) {}

    public function prove(string $bearer, string $account): array
    {
        $claims = $this->assertions->verify($bearer, $account, now()->timestamp);
        $db = $this->database->connection();
        $identity = $this->identities->active($db)->where('id', $claims['sub'])->first(['global_revocation_epoch']);
        if ($identity === null || (int) $identity->global_revocation_epoch !== $claims['rev_epoch']) {
            throw self::revoked();
        }
        $membership = $this->memberships->activeAccount($db, $claims['sub'], $account);
        if ((int) $membership->account_revocation_epoch !== $claims['acc_rev_epoch'] || (int) $membership->policy_epoch !== $claims['pol_epoch']) {
            throw self::revoked();
        }
        if (isset($claims['pat_id'])) {
            $this->requireLivePat($db, $claims);
        }
        if (isset($claims['impersonation_grant_id'])) {
            $this->requireLiveImpersonation($db, $claims);
        }

        return $claims;
    }

    private function requireLivePat(Connection $db, array $claims): void
    {
        $current = $db->table('identity.cp_identities_pat')->where([
            'id' => $claims['pat_id'], 'tokenable_id' => $claims['sub'], 'account_id' => $claims['aud'],
            'company_id' => $claims['company_id'], 'active_role_id' => $claims['active_role_id'],
            'issued_account_epoch' => $claims['acc_rev_epoch'],
        ])->whereNull('revoked_at')->where('expires_at', '>', now())->exists();
        if (!$current) {
            throw self::revoked();
        }
    }

    private function requireLiveImpersonation(Connection $db, array $claims): void
    {
        $support = $this->identities->active($db)->where('id', $claims['support_identity_id'])
            ->where('global_revocation_epoch', $claims['support_rev_epoch'])->exists();
        $grant = $db->table('identity.cp_impersonation_grants')->where([
            'id' => $claims['impersonation_grant_id'], 'target_identity_id' => $claims['sub'],
            'support_identity_id' => $claims['support_identity_id'], 'target_account_id' => $claims['aud'],
        ])->whereNull('revoked_at')->where('expires_at', '>', now())->exists();
        if (!$support || !$grant) {
            throw self::revoked();
        }
    }

    private static function revoked(): IdentityProblem
    {
        return new IdentityProblem('identity_revoked', 401);
    }
}
