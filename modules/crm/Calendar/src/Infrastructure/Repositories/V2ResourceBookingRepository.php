<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Calendar\Contracts\ResourceBooking;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;

final readonly class V2ResourceBookingRepository implements ResourceBooking
{
    public function __construct(
        private PgResourceBookingRepository $legacy,
        private StateMachineSqlGuard $stateGuard,
    ) {}

    public function book(Connection $db, string $company, string $actor, string $resource, ?string $event,
        DateTimeImmutable $from, DateTimeImmutable $until, string $key, ?DateTimeImmutable $heldUntil): array
    {
        if (!$this->isV2($db)) {
            return $this->legacy->book($db, $company, $actor, $resource, $event, $from, $until, $key, $heldUntil);
        }

        $existing = $db->table('calendar.resource_bookings')->useWritePdo()
            ->where(['company_id' => $company, 'booked_by' => $actor, 'idempotency_key' => $key])
            ->first(['id', 'resource_id', 'event_id', 'status', 'held_until', $db->raw('lower(slot) AS starts_at'),
                $db->raw('upper(slot) AS ends_at')]);
        if ($existing !== null) {
            return $this->replay($existing, $resource, $event, $from, $until);
        }

        $this->stateGuard->runGuarded(
            'calendar.resource_booking',
            ['calendar.resource_bookings'],
            static fn () => $db->table('calendar.resource_bookings')->where(['company_id' => $company, 'resource_id' => $resource, 'status' => 'held'])
                ->whereRaw('held_until <= pg_catalog.clock_timestamp()')
                ->whereRaw("slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')", [$from->format(DATE_ATOM), $until->format(DATE_ATOM)])
                ->update(['status' => 'expired']),
            $db,
        );
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO calendar.resource_bookings
                (company_id, resource_id, booked_by, event_id, slot, status, held_until, idempotency_key)
            VALUES (?, ?, ?, ?, pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)'), ?, ?, ?)
            ON CONFLICT (company_id, booked_by, idempotency_key) DO SELECT FOR UPDATE
            RETURNING id, resource_id, event_id, lower(slot) AS starts_at, upper(slot) AS ends_at, status, held_until
            SQL, [
                $company, $resource, $actor, $event, $from->format(DATE_ATOM), $until->format(DATE_ATOM),
                $heldUntil === null ? 'confirmed' : 'held', $heldUntil?->format(DATE_ATOM), $key,
            ], false);

        return $this->replay($row, $resource, $event, $from, $until);
    }

    public function release(Connection $db, string $company, string $actor, string $id): bool
    {
        if (!$this->isV2($db)) {
            return $this->legacy->release($db, $company, $actor, $id);
        }

        return $this->stateGuard->runGuarded(
            'calendar.resource_booking',
            ['calendar.resource_bookings'],
            static fn (): bool => $db->table('calendar.resource_bookings')->where(['company_id' => $company, 'id' => $id, 'booked_by' => $actor])
                ->whereIn('status', ['held', 'confirmed', 'released'])->update(['status' => 'released']) === 1,
            $db,
        );
    }

    public function expire(Connection $db, string $company, string $id): bool
    {
        if (!$this->isV2($db)) {
            return $this->legacy->expire($db, $company, $id);
        }

        return $this->stateGuard->runGuarded(
            'calendar.resource_booking',
            ['calendar.resource_bookings'],
            static fn (): bool => $db->table('calendar.resource_bookings')->where(['company_id' => $company, 'id' => $id, 'status' => 'held'])
                ->whereRaw('held_until <= pg_catalog.clock_timestamp()')->update(['status' => 'expired']) === 1,
            $db,
        );
    }

    private function isV2(Connection $db): bool
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.resource_bookings') IS NOT NULL", [], false);
    }

    /** @return array<string, mixed> */
    private function replay(object $row, string $resource, ?string $event, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        if ($row->resource_id !== $resource || $row->event_id !== $event
            || new DateTimeImmutable($row->starts_at) != $from || new DateTimeImmutable($row->ends_at) != $until) {
            throw CalendarProblems::fromCode('idempotency_payload_mismatch', 409, 'The booking key is already in use.');
        }

        return (array) $row;
    }
}
