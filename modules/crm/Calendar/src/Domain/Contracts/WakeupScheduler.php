<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use DateTimeImmutable;

/**
 * Schedules and cancels delayed `VALARM` reminders in `WakeupDriver` (0 network I/O in DB TX).
 */
interface WakeupScheduler
{
    #[\NoDiscard]
    public function scheduleReminder(
        string $companyId,
        string $eventId,
        string $dedupeKey,
        DateTimeImmutable $dueAtUtc,
        int $offsetMinutes,
    ): string;

    public function cancelRemindersForEvent(string $companyId, string $eventId): void;
}
