<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\SessionRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Domain\PatPolicy;

final readonly class IssueAssertionAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private MembershipRepositoryPort $memberships,
        private SessionRepositoryPort $sessions,
        private PersonalAccessTokenRepositoryPort $tokens,
        private Ed25519AssertionIssuer $assertions,
        private ClockPort $clock,
    ) {}

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{account_id: string, expires_in: int, assertion: string}
     */
    public function execute(string $identity, string $sessionId, string $account, array $key): array
    {
        return $this->transactions->transaction(function () use ($identity, $sessionId, $account, $key): array {
            $principal = $this->identities->lockActiveById($identity);
            $now = $this->clock->now();
            if ($this->sessions->findLiveSession($identity, $sessionId, $now) === null) {
                throw new IdentityProblem('unauthenticated', 401);
            }
            $membership = $this->memberships->requireActiveAccount($identity, $account);

            return [
                'account_id' => $membership->account_id,
                'expires_in' => Ed25519AssertionIssuer::TTL,
                'assertion' => $this->assertions->issue(
                    $key,
                    $principal->id,
                    $membership->account_id,
                    (int) $principal->global_revocation_epoch,
                    (int) $membership->account_revocation_epoch,
                    (int) $membership->policy_epoch,
                    $now->getTimestamp(),
                ),
            ];
        });
    }

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{account_id: string, assertion: string, expires_in: int}
     */
    public function forPersonalAccessToken(string $identity, string $account, string $tokenId, array $key): array
    {
        return $this->transactions->transaction(function () use ($identity, $account, $tokenId, $key): array {
            $principal = $this->identities->lockActiveById($identity);
            $now = $this->clock->now();
            $token = $this->tokens->findActiveToken($tokenId, $identity, $account, $now)
                ?? throw new IdentityProblem('unauthenticated', 401);
            $membership = $this->memberships->requireActiveAccount($identity, $account);
            if ((int) $token->issued_account_epoch !== (int) $membership->account_revocation_epoch) {
                throw new IdentityProblem('identity_revoked', 401);
            }
            $abilities = PatPolicy::abilities(json_decode((string) $token->abilities, true, flags: JSON_THROW_ON_ERROR));
            $assertion = $this->assertions->issue(
                $key,
                $identity,
                $account,
                (int) $principal->global_revocation_epoch,
                (int) $membership->account_revocation_epoch,
                (int) $membership->policy_epoch,
                $now->getTimestamp(),
                [
                    'pat_id' => $tokenId,
                    'company_id' => $token->company_id,
                    'active_role_id' => $token->active_role_id,
                    'abilities' => $abilities,
                ],
            );

            return [
                'account_id' => $account,
                'assertion' => $assertion,
                'expires_in' => Ed25519AssertionIssuer::TTL,
            ];
        });
    }
}
