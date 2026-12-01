<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Contracts;

use FlexCrm\Modules\Crm\Domain\Deal\SyncedQuote;

/** Commerce publishes authoritative quote data on the verified company transaction before CRM sync. */
interface QuoteSnapshotPort
{
    public function publish(string $dealId, SyncedQuote $quote): void;

    public function find(string $dealId, string $quoteId): ?SyncedQuote;
}
