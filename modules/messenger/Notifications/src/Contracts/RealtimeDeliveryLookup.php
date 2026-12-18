<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Contracts;

/** Optional receipt lookup. A broker without durable receipts cannot confirm a lost response. */
interface RealtimeDeliveryLookup
{
    /** Confirm acceptance of the original publication only, without sending a message. */
    public function acknowledged(string $account, ?string $company, string $recipient, string $sourceEvent, string $event): bool;
}
