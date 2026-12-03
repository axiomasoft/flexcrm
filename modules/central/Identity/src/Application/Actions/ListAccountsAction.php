<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Actions;

use FlexCrm\Modules\Identity\Application\Ports\MembershipRepository;

final readonly class ListAccountsAction
{
    public function __construct(private MembershipRepository $memberships) {}

    /** @return list<object> */
    public function execute(string $identity): array
    {
        return $this->memberships->listActiveAccounts($identity);
    }
}
