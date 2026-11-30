<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Quotas;

use FlexCrm\Modules\Entitlements\Application\Ports\DeadlinePort;
use FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepositoryPort;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;

final readonly class SeatOccupancyHandler
{
    public const string METRIC = QuotaMetrics::SEAT_METRIC;

    public function __construct(private SeatQuotaRepositoryPort $repository) {}

    public function acquire(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        DeadlinePort $deadline,
    ): QuotaCommandResult {
        return $this->repository->acquire($accountId, $issuerCell, $operationId, $idempotencyKey, $seatHolderId, $deadline);
    }

    public function release(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        ?string $allocationRef,
        DeadlinePort $deadline,
    ): QuotaCommandResult {
        return $this->repository->release($accountId, $issuerCell, $operationId, $idempotencyKey, $seatHolderId, $allocationRef, $deadline);
    }
}
