<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\WorkOrder;
use FlexCrm\Verticals\Construction\Domain\Entities\WorkOrderProgress;

interface WorkOrderRepository
{
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $workOrderId, bool $forUpdate = false): ?WorkOrder;

    /**
     * @return list<WorkOrder>
     */
    #[\NoDiscard]
    public function listBySite(string $accountId, string $companyId, string $siteId, ?string $status = null): array;

    public function save(WorkOrder $workOrder): void;

    #[\NoDiscard]
    public function findProgressById(string $accountId, string $companyId, string $progressId, bool $forUpdate = false): ?WorkOrderProgress;

    /**
     * @param list<string> $progressIds
     * @return list<WorkOrderProgress>
     */
    #[\NoDiscard]
    public function listProgressByIds(string $accountId, string $companyId, array $progressIds, bool $forUpdate = false): array;

    /**
     * @return list<WorkOrderProgress>
     */
    #[\NoDiscard]
    public function listProgressByOrder(string $accountId, string $companyId, string $workOrderId): array;

    public function saveProgress(WorkOrderProgress $progress): void;
}
