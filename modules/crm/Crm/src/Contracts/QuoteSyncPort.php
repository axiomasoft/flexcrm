<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Contracts;

use FlexChassis\Kernel\Database\InTransactionPort;
use FlexCrm\Modules\Crm\Domain\Deal\SyncedQuote;

interface QuoteSyncPort
{
    #[InTransactionPort('Persist a priced Commerz quote snapshot in the same tenant transaction.')]
    public function attachSyncedQuoteItems(string $dealId, SyncedQuote $quote): DealTotalsDto;

    #[InTransactionPort('Freeze the deal FX snapshot with its originating Commerz order.')]
    public function linkOrder(string $dealId, string $quoteId, string $orderId): void;
}
