<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\Clock;
use FlexCrm\Modules\Identity\Application\Ports\IdentityRepository;
use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;
use FlexCrm\Modules\Identity\Application\Ports\TransactionManager;
use FlexCrm\Modules\Identity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\Identity\Domain\Problems\IdentityProblems;

final readonly class RevokeMembershipAction
{
    public function __construct(
        private TransactionManager $transactions,
        private IdentityRepository $identities,
        private MembershipRepository $memberships,
        private RevocationCoordinator $revocations,
        private Clock $clock,
    ) {}

    /** @return array{account_id: string, identity_id: string, revocation_epoch: int} */
    public function execute(string $identity, string $account, string $reason, string $trace): array
    {
        return $this->transactions->transaction(function () use ($identity, $account, $reason, $trace): array {
            $this->identities->lockActiveById($identity);
            $row = $this->memberships->findMembership($identity, $account)
                ?? throw IdentityProblems::forCode('membership_revoked', 403);
            $epoch = (int) $row->account_revocation_epoch;
            if ($row->membership_status !== 'removed') {
                ++$epoch;
                $this->memberships->markRemoved($identity, $account, $epoch, $this->clock->now());
                $this->memberships->clearActiveAccountOnSessions($identity, $account);
                $this->revocations->recordMembershipRevocation($identity, $account, $epoch, $reason, $trace);
            }

            return [
                'account_id' => $account,
                'identity_id' => $identity,
                'revocation_epoch' => $epoch,
            ];
        });
    }
}
