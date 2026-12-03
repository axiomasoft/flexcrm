<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Services;

use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\ImpersonationRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\PersonalAccessTokenRepository;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;
use FlexChassis\Kernel\Problem\DomainProblem;

final readonly class AssertionAdmissionService
{
    public function __construct(
        private Ed25519AssertionIssuer $assertions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private PersonalAccessTokenRepository $tokens,
        private ImpersonationRepository $impersonations,
        private Clock $clock,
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

    private static function revoked(): DomainProblem
    {
        return IdentityProblems::forCode('identity_revoked', 401);
    }
}
