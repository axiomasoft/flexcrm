<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Actions;

use FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort;

final readonly class ListAccountsAction
{
    public function __construct(private MembershipRepositoryPort $memberships) {}

    /** @return list<object> */
    public function execute(string $identity): array
    {
        return $this->memberships->listActiveAccounts($identity);
    }
}
