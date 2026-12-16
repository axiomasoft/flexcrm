<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Contracts;

interface AccountReservations
{
    /** Called inside the server-side order transaction, before the quote is priced. */
    #[\NoDiscard]
    public function reserve(string $orderId, string $orderLineId, string $ownerIdentityId): ReservedAccount;
}
