<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

use DateTimeImmutable;

interface SubscriptionSchedulePort
{
    public function materializeDue(DateTimeImmutable $asOf): int;

    public function currentPeriodEnd(string $scheduleRef, string $occurrenceRef, DateTimeImmutable $asOf): DateTimeImmutable;

    /** @return array<string, mixed> */
    public function applyRevision(string $scheduleRef, object $approvedRevision, string $componentKind, DateTimeImmutable $effectiveAt): array;

    /** @return array<string, mixed> */
    public function applyOverdraftAdjustment(string $route, int $deltaMinor, object $approvedCommand): array;
}
