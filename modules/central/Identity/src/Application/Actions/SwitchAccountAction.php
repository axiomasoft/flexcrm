<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\SessionRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class SwitchAccountAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private SessionRepository $sessions,
        private Ed25519AssertionIssuer $assertions,
        private Clock $clock,
    ) {}

    /**
     * @param  array{kid: string, key: string}  $key
     * @return array{account_id: string, expires_in: int, assertion: string, company_id: ?string}
     */
    public function execute(string $identity, string $sessionId, string $account, ?string $company, array $key): array
    {
        return $this->transactions->transaction(function () use ($identity, $sessionId, $account, $company, $key): array {
            $principal = $this->identities->lockActiveById($identity);
            $now = $this->clock->now();
            if ($this->sessions->findLiveSession($identity, $sessionId, $now) === null) {
                throw IdentityProblems::forCode('unauthenticated', 401);
            }
            $membership = $this->memberships->requireActiveAccount($identity, $account);
            if ($company !== null && $company !== $membership->last_company_id) {
                throw IdentityProblems::forCode('company_scope_unverified', 403);
            }
            $company ??= $membership->last_company_id;
            $this->sessions->updateActiveScope($sessionId, $account, $company);
            $this->memberships->touchLastAccessed($identity, $account, $now);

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
                'company_id' => $company,
            ];
        });
    }
}
