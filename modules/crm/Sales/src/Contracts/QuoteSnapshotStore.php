<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;

/** Commerce publishes authoritative quote data on the verified company transaction before CRM sync. */
interface QuoteSnapshotStore
{
    public function publish(string $dealId, SyncedQuote $quote): void;

    public function find(string $dealId, string $quoteId): ?SyncedQuote;
}
