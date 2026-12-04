<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\Estimate;
use FlexCrm\Verticals\Construction\Domain\Entities\EstimateItem;

interface EstimateRepository
{
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $estimateId, bool $forUpdate = false): ?Estimate;

    /**
     * @return list<Estimate>
     */
    #[\NoDiscard]
    public function listBySite(string $accountId, string $companyId, string $siteId): array;

    /**
     * @return list<EstimateItem>
     */
    #[\NoDiscard]
    public function listItems(string $accountId, string $companyId, string $estimateId, bool $forUpdate = false): array;

    /**
     * Locks and loads specific `cns_estimate_items` rows with `SELECT ... FOR UPDATE` (`S01`).
     *
     * @param list<string> $itemIds
     * @return array<string, EstimateItem> Map of `item_id => EstimateItem`
     */
    #[\NoDiscard]
    public function lockItemsForUpdate(string $accountId, string $companyId, array $itemIds): array;

    /**
     * @param list<EstimateItem> $items
     */
    public function saveEstimateWithItems(Estimate $estimate, array $items): void;

    public function saveEstimate(Estimate $estimate): void;

    public function updateItemClosedQuantity(string $accountId, string $companyId, string $itemId, string $closedQuantityCumulFixed6): void;
}
