<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Ports;

use FlexCrm\Modules\Entitlements\Application\Quotas\QuotaCommandResult;

interface CapacityQuotaRepositoryPort
{
    public function acquire(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $metricKey,
        string $resourceId,
        string $amountMinor,
        DeadlinePort $deadline,
    ): QuotaCommandResult;

    public function release(
        string $accountId,
        string $issuerCell,
        string $operationId,
        string $idempotencyKey,
        string $metricKey,
        string $resourceId,
        string $allocationRef,
        DeadlinePort $deadline,
    ): QuotaCommandResult;
}
