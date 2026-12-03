<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Deal\Ports;

use FlexCrm\Modules\Sales\Contracts\DealTotalsDto;
use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;

interface DealItemsRepository
{
    /** @return array<string, mixed>|null */
    public function syncedQuote(string $dealId): ?array;

    public function syncQuote(string $dealId, SyncedQuote $quote): void;

    public function replace(string $dealId, DealTotalsDto $totals, string $discountType, int $bps, int $baseMinor, ?string $quoteId): void;

    public function matches(string $dealId, DealTotalsDto $totals, string $discountType, int $bps): bool;

    public function linkOrder(string $dealId, string $orderId): void;
}
