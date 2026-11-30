<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Services;

use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ImpersonationRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;

final readonly class AssertionAdmissionService
{
    public function __construct(
        private Ed25519AssertionIssuer $assertions,
        private IdentityRepositoryPort $identities,
        private MembershipRepositoryPort $memberships,
        private PersonalAccessTokenRepositoryPort $tokens,
        private ImpersonationRepositoryPort $impersonations,
        private ClockPort $clock,
    ) {}

    /** @return array<string, mixed> */
    public function prove(string $bearer, string $account): array
    {
        $now = $this->clock->now();
        $claims = $this->assertions->verify($bearer, $account, $now->getTimestamp());
        $identity = $this->identities->findActiveById($claims['sub']);
        if ($identity === null || (int) $identity->global_revocation_epoch !== $claims['rev_epoch']) {
            throw self::revoked();
        }
        $membership = $this->memberships->requireActiveAccount($claims['sub'], $account);
        if ((int) $membership->account_revocation_epoch !== $claims['acc_rev_epoch']
            || (int) $membership->policy_epoch !== $claims['pol_epoch']) {
            throw self::revoked();
        }
        if (isset($claims['pat_id'])) {
            $live = $this->tokens->hasLiveToken(
                $claims['pat_id'],
                $claims['sub'],
                $claims['aud'],
                $claims['company_id'],
                $claims['active_role_id'],
                $claims['acc_rev_epoch'],
                $now,
            );
            if (!$live) {
                throw self::revoked();
            }
        }
        if (isset($claims['impersonation_grant_id'])) {
            $supportLive = $this->identities->hasActiveWithGlobalEpoch(
                $claims['support_identity_id'],
                $claims['support_rev_epoch'],
            );
            $grantLive = $this->impersonations->hasLiveGrant(
                $claims['impersonation_grant_id'],
                $claims['sub'],
                $claims['support_identity_id'],
                $claims['aud'],
                $now,
            );
            if (!$supportLive || !$grantLive) {
                throw self::revoked();
            }
        }

        return $claims;
    }

    private static function revoked(): IdentityProblem
    {
        return new IdentityProblem('identity_revoked', 401);
    }
}
