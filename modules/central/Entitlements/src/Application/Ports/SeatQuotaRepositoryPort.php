<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;

interface SeatQuotaRepositoryPort
{
    public function acquire(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        DeadlinePort $deadline,
    ): QuotaCommandResult;

    public function release(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $seatHolderId,
        ?string $allocationRef,
        DeadlinePort $deadline,
    ): QuotaCommandResult;
}
