<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use Illuminate\Database\Connection;

final readonly class GuardedCalendarEventRepository implements CalendarEventStore
{
    public function __construct(
        private PgCalendarEventRepository $inner,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    public function event(Connection $db, string $id, bool $lock = false): object
    {
        return $this->inner->event($db, $id, $lock);
    }

    public function save(Connection $db, string $company, string $id, array $fields): object
    {
        if (!array_key_exists('status', $fields)) {
            return $this->inner->save($db, $company, $id, $fields);
        }

        $table = (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.events') IS NOT NULL", [], false)
            ? 'calendar.events'
            : 'office_ops.cal_events';

        return $this->stateGuard->runGuarded(
            'calendar.event',
            [$table],
            fn (): object => $this->inner->save($db, $company, $id, $fields),
            $db,
        );
    }

    public function window(Connection $db, string $calendar, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        return $this->inner->window($db, $calendar, $from, $until);
    }

    public function beyondHorizon(Connection $db, string $calendar, DateTimeImmutable $until): array
    {
        return $this->inner->beyondHorizon($db, $calendar, $until);
    }

    public function replaceFuture(Connection $db, object $event, DateTimeImmutable $from, array $instances): void
    {
        $this->inner->replaceFuture($db, $event, $from, $instances);
    }

    public function overrides(Connection $db, string $id): array
    {
        return $this->inner->overrides($db, $id);
    }

    public function override(Connection $db, object $event, DateTimeImmutable $occurrence, string $local, array $fields): void
    {
        $this->inner->override($db, $event, $occurrence, $local, $fields);
    }

    public function replaceOverrides(Connection $db, object $event, array $overrides): void
    {
        $this->inner->replaceOverrides($db, $event, $overrides);
    }

    public function moveOverrides(Connection $db, object $event, string $newId, DateTimeImmutable $from): void
    {
        $this->inner->moveOverrides($db, $event, $newId, $from);
    }

    public function respond(Connection $db, string $company, string $id, string $actor, string $status): bool
    {
        return $this->inner->respond($db, $company, $id, $actor, $status);
    }

    public function syncAttendees(Connection $db, string $company, string $eventId, array $userIds): array
    {
        return $this->inner->syncAttendees($db, $company, $eventId, $userIds);
    }

    public function attendees(Connection $db, string $company, string $eventId): array
    {
        return $this->inner->attendees($db, $company, $eventId);
    }

    public function isAttendee(Connection $db, string $company, string $eventId, string $actorId): bool
    {
        return $this->inner->isAttendee($db, $company, $eventId, $actorId);
    }

    public function bumpVersion(Connection $db, string $company, string $id): object
    {
        return $this->inner->bumpVersion($db, $company, $id);
    }

    public function activeBookingResourceId(Connection $db, string $company, string $eventId): ?string
    {
        return $this->inner->activeBookingResourceId($db, $company, $eventId);
    }
}
