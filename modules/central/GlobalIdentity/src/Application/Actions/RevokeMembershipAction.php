<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort;
use FlexCrm\Modules\GlobalIdentity\Application\Services\RevocationCoordinator;
use FlexCrm\Modules\GlobalIdentity\Domain\IdentityProblem;

final readonly class RevokeMembershipAction
{
    public function __construct(
        private TransactionManagerPort $transactions,
        private IdentityRepositoryPort $identities,
        private MembershipRepositoryPort $memberships,
        private RevocationCoordinator $revocations,
        private ClockPort $clock,
    ) {}

    /** @return array{account_id: string, identity_id: string, revocation_epoch: int} */
    public function execute(string $identity, string $account, string $reason, string $trace): array
    {
        return $this->transactions->transaction(function () use ($identity, $account, $reason, $trace): array {
            $this->identities->lockActiveById($identity);
            $row = $this->memberships->findMembership($identity, $account)
                ?? throw new IdentityProblem('membership_revoked', 403);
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
