<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Application\Actions;

use FlexCrm\Modules\TenantCommerce\Contracts\QuoteDealSyncPort;

final readonly class SyncQuoteToDealHandler
{
    public function __construct(private QuoteDealSyncPort $deals) {}

    public function execute(array $store, array $quote, string $deal, string $order): void
    {
        // Both CRM ports already participate in the verified tenant transaction.
        $this->deals->sync($store, $deal, $quote);
        $this->deals->linkOrder($store, $deal, $quote['id'], $order);
    }
}
