<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;

/**
 * Pure role contract for `calendar.events` persistence, OCC updates, and FreeBusy lookup.
 */
interface EventRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $eventId, bool $forUpdate = false): ?CalendarEvent;

    /**
     * @return list<CalendarEvent>
     */
    #[\NoDiscard]
    public function listByRange(
        string $companyId,
        ?string $calendarId,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array;

    /**
     * @param list<string> $calendarIds
     * @return list<CalendarEvent>
     */
    #[\NoDiscard]
    public function listBusyForCalendars(
        string $companyId,
        array $calendarIds,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array;

    #[\NoDiscard]
    public function create(CalendarEvent $event): CalendarEvent;

    #[\NoDiscard]
    public function updateWithOcc(CalendarEvent $event, int $expectedVersion): CalendarEvent;
}
