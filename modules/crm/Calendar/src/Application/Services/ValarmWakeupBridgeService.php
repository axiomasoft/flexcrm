<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;

/**
 * Bridges `VALARM` reminder offsets on calendar events into `WakeupDriver` without network I/O.
 */
final readonly class ValarmWakeupBridgeService
{
    public function __construct(
        private WakeupScheduler $wakeups,
    ) {}

    /**
     * @return list<string> Scheduled wakeup identifiers
     */
    #[\NoDiscard]
    public function scheduleAlarmsForEvent(CalendarEvent $event, ?DateTimeImmutable $nowUtc = null): array
    {
        if ($event->status === 'cancelled' || $event->valarmOffsetMinutes === []) {
            return [];
        }

        $now = $nowUtc ?? new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $scheduled = [];
        $seen = [];

        foreach ($event->valarmOffsetMinutes as $offsetMinutes) {
            if ($offsetMinutes < 0 || $offsetMinutes > 43200 || isset($seen[$offsetMinutes])) {
                continue;
            }
            $seen[$offsetMinutes] = true;

            $dueAt = $event->startsAtUtc->modify(sprintf('-%d minutes', $offsetMinutes));
            if ($dueAt < $now) {
                continue;
            }

            $dedupeKey = sprintf('calendar:valarm:%s:%d:%d', $event->id, $event->icalSequence, $offsetMinutes);
            $scheduled[] = $this->wakeups->scheduleReminder(
                companyId: $event->companyId,
                eventId: $event->id,
                dedupeKey: $dedupeKey,
                dueAtUtc: $dueAt,
                offsetMinutes: $offsetMinutes,
            );
        }

        return $scheduled;
    }

    public function cancelAlarmsForEvent(string $companyId, string $eventId): void
    {
        $this->wakeups->cancelRemindersForEvent($companyId, $eventId);
    }
}
