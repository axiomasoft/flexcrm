<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for scheduling delayed wakeups via `WakeupDriver` (zero cron polling).
 */
interface WakeupScheduler
{
    /**
     * @param array<string, scalar|null|array<mixed>> $payload
     */
    #[\NoDiscard]
    public function schedule(
        string $companyId,
        string $entityType,
        string $entityId,
        string $wakeupType,
        string $dedupeKey,
        DateTimeImmutable $dueAtUtc,
        array $payload = [],
        ?string $correlationId = null,
        ?OperationContext $context = null,
    ): string;

    #[\NoDiscard]
    public function cancel(
        string $companyId,
        string $wakeupType,
        string $dedupeKey,
        ?OperationContext $context = null,
    ): ?string;
}
