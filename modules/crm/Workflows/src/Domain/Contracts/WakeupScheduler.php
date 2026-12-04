<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Delayed wakeup scheduler bridging `Automation` timers to `WakeupDriver` using `dedupe_key`.
 */
interface WakeupScheduler
{
    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public function schedule(
        string $companyId,
        string $entityRef,
        string $wakeupType,
        string $dedupeKey,
        DateTimeImmutable $fireAtUtc,
        array $payload,
        OperationContext $ctx,
    ): string;

    public function cancelByDedupeKey(string $companyId, string $dedupeKey): bool;
}
