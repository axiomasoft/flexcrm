<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Contracts;

interface QuoteDealSyncPort
{
    public function sync(array $store, string $dealId, array $quote): void;

    public function linkOrder(array $store, string $dealId, string $quoteId, string $orderId): void;

    public function fxTerms(array $store, string $dealId): array;
}
