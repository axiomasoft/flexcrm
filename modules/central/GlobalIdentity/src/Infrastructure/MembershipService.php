<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Actions\ListAccountsAction;
use FlexCrm\Modules\GlobalIdentity\Application\Actions\RevokeMembershipAction;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\Repositories\PostgresMembershipRepository;
use Illuminate\Database\Connection;

final readonly class MembershipService
{
    public function __construct(
        private ListAccountsAction $listAccounts,
        private RevokeMembershipAction $revokeMembership,
        private PostgresMembershipRepository $memberships,
    ) {}

    /** @return list<object> */
    public function accounts(string $identity): array
    {
        return $this->listAccounts->execute($identity);
    }

    public function activeAccount(Connection $db, string $identity, string $account): object
    {
        return $this->memberships->requireActiveAccountOn($db, $identity, $account);
    }

    /** @return array{account_id: string, identity_id: string, revocation_epoch: int} */
    public function revoke(string $identity, string $account, string $reason, string $trace): array
    {
        return $this->revokeMembership->execute($identity, $account, $reason, $trace);
    }
}
