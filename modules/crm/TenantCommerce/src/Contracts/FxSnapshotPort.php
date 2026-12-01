<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Contracts;

interface FxSnapshotPort
{
    public function finalize(array $store, array $order, string $quoteId, array $terms): void;

    public function find(array $store, string $orderId): ?array;
}
