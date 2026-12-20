<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use Illuminate\Database\Connection;

final readonly class V2CaldavObjectRepository implements CaldavObjectStore
{
    public function __construct(
        private PgCaldavObjectRepository $legacy,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    public function byUri(Connection $db, string $calendar, string $uri): ?object
    {
        if (!$this->isV2($db)) {
            return $this->legacy->byUri($db, $calendar, $uri);
        }

        return $db->table('calendar.events')->useWritePdo()->where('calendar_id', $calendar)
            ->whereNotNull('ical_object_uri')->where('status', '<>', 'cancelled')
            ->where('ical_object_uri', $uri)->first();
    }

    public function byUid(Connection $db, string $calendar, string $uid): ?object
    {
        if (!$this->isV2($db)) {
            return $this->legacy->byUid($db, $calendar, $uid);
        }

        return $db->table('calendar.events')->useWritePdo()->where(['calendar_id' => $calendar, 'ical_uid' => $uid])->first();
    }

    public function objects(Connection $db, string $calendar): array
    {
        if (!$this->isV2($db)) {
            return $this->legacy->objects($db, $calendar);
        }

        return $db->table('calendar.events')->useWritePdo()->where('calendar_id', $calendar)
            ->whereNotNull('ical_object_uri')->where('status', '<>', 'cancelled')
            ->orderBy('ical_object_uri')->limit(1000)->get()->all();
    }

    public function changes(Connection $db, object $calendar, ?string $token, ?int $limit): ?array
    {
        return $this->legacy->changes($db, $calendar, $token, $limit);
    }

    public function recordChange(Connection $db, object $event, string $uri, string $kind): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->recordChange($db, $event, $uri, $kind);

            return;
        }

        $db->statement(<<<'SQL'
            WITH bumped AS (
                UPDATE calendar.calendars SET sync_token_seq = sync_token_seq + 1, ctag = ctag + 1
                WHERE id = ? AND company_id = ? RETURNING id, company_id, sync_token_seq
            )
            INSERT INTO calendar.calendar_changes (calendar_id, company_id, sync_token_seq, object_uri, change_kind)
            SELECT id, company_id, sync_token_seq, ?, ? FROM bumped
            SQL, [$event->calendar_id, $event->company_id, $uri, $kind]);
    }

    public function hasActiveResourceBookings(Connection $db, object $event): bool
    {
        if (!$this->isV2($db)) {
            return $this->legacy->hasActiveResourceBookings($db, $event);
        }

        return $db->table('calendar.resource_bookings')->useWritePdo()
            ->where(['company_id' => $event->company_id, 'event_id' => $event->id])
            ->whereIn('status', ['held', 'confirmed'])->exists();
    }

    public function releaseEventBookings(Connection $db, object $event): void
    {
        if (!$this->isV2($db)) {
            $this->legacy->releaseEventBookings($db, $event);

            return;
        }

        $this->stateGuard->runGuarded(
            'calendar.resource_booking',
            ['calendar.resource_bookings'],
            static fn () => $db->table('calendar.resource_bookings')
                ->where(['company_id' => $event->company_id, 'event_id' => $event->id])
                ->whereIn('status', ['held', 'confirmed'])
                ->update(['status' => 'released']),
            $db,
        );
    }

    private function isV2(Connection $db): bool
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.calendar_changes') IS NOT NULL", [], false);
    }
}
