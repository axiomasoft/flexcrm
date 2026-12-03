<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexChassis\Kernel\Database\InTransactionPort;
use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;

interface QuoteSyncPort
{
    #[InTransactionPort('Persist a priced Commerz quote snapshot in the same tenant transaction.')]
    public function attachSyncedQuoteItems(string $dealId, SyncedQuote $quote): DealTotalsDto;

    #[InTransactionPort('Freeze the deal FX snapshot with its originating Commerz order.')]
    public function linkOrder(string $dealId, string $quoteId, string $orderId): void;
}
