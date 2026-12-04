<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

/**
 * Pure role contract for monthly-partitioned `sales.timeline_entries` and `sales.activities`.
 *
 * @phpstan-type TimelineEntryRecord array<string, mixed>
 * @phpstan-type ActivityRecord array<string, mixed>
 */
interface TimelineRepository
{
    /**
     * @param array<string, mixed> $entry
     * @return TimelineEntryRecord
     */
    #[\NoDiscard]
    public function appendEntry(array $entry): array;

    /**
     * @param array<string, mixed> $activity
     * @return ActivityRecord
     */
    #[\NoDiscard]
    public function recordActivity(array $activity): array;

    /**
     * @return list<TimelineEntryRecord>
     */
    #[\NoDiscard]
    public function listTimeline(
        string $companyId,
        string $entityType,
        string $entityId,
        int $limit = 50,
        ?string $beforeOccurredAt = null,
    ): array;
}
