<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
use FlexCrm\Modules\Calendar\Domain\Entities\MeetingResource;
use FlexCrm\Modules\Calendar\Domain\Entities\ResourceBooking;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\TimeSlotRange;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;
use stdClass;
use Throwable;

/**
 * PostgreSQL 19 repository for `calendar.resources` and `calendar.resource_bookings`.
 * Translates GiST `EXCLUDE` SQLSTATE `23P01` violations into `409 calendar.slot_conflict`.
 */
final readonly class PgResourceBookingRepository implements ResourceBookingRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function listResources(string $companyId, ?string $kind = null): array
    {
        $sql = 'SELECT * FROM calendar.resources WHERE company_id = ?::uuid';
        $bindings = [$companyId];
        if ($kind !== null && $kind !== '') {
            $sql .= ' AND kind = ?';
            $bindings[] = $kind;
        }
        $sql .= ' ORDER BY code ASC, id ASC';

        $rows = $this->conn()->select($sql, $bindings);
        $out = [];
        foreach ($rows as $row) {
            $d = $row instanceof stdClass ? (array) $row : (array) $row;
            $out[] = new MeetingResource(
                id: (string) ($d['id'] ?? ''),
                companyId: (string) ($d['company_id'] ?? $companyId),
                calendarId: (string) ($d['calendar_id'] ?? ''),
                kind: (string) ($d['kind'] ?? 'meeting_room'),
                code: (string) ($d['code'] ?? ''),
                title: (string) ($d['title'] ?? ''),
                capacity: (int) ($d['capacity'] ?? 1),
                bookingWindowDays: (int) ($d['booking_window_days'] ?? 180),
            );
        }

        return $out;
    }

    public function listBookingsInRange(
        string $companyId,
        string $resourceId,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array {
        $rows = $this->conn()->select(
            "SELECT id, company_id, resource_id, event_id, booked_by_user_id,
                    lower(slot) AS starts_at_utc, upper(slot) AS ends_at_utc, status
             FROM calendar.resource_bookings
             WHERE company_id = ?::uuid
               AND resource_id = ?::uuid
               AND status <> 'cancelled'
               AND slot && tstzrange(?::timestamptz, ?::timestamptz, '[)')
             ORDER BY lower(slot) ASC, id ASC",
            [
                $companyId,
                $resourceId,
                $fromUtc->format(\DateTimeInterface::ATOM),
                $untilUtc->format(\DateTimeInterface::ATOM),
            ],
        );

        return array_map(self::hydrateBooking(...), $rows);
    }

    public function findBookingById(string $companyId, string $bookingId, bool $forUpdate = false): ?ResourceBooking
    {
        $sql = 'SELECT id, company_id, resource_id, event_id, booked_by_user_id,
                       lower(slot) AS starts_at_utc, upper(slot) AS ends_at_utc, status
                FROM calendar.resource_bookings
                WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->conn()->selectOne($sql, [$companyId, $bookingId]);

        return $row !== null ? self::hydrateBooking($row) : null;
    }

    public function createConfirmed(ResourceBooking $booking): ResourceBooking
    {
        try {
            $this->conn()->statement(
                'INSERT INTO calendar.resource_bookings (
                    id, company_id, resource_id, event_id, booked_by_user_id, slot, status
                 ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::tstzrange, ?
                 )',
                [
                    $booking->id,
                    $booking->companyId,
                    $booking->resourceId,
                    $booking->eventId,
                    $booking->bookedByUserId,
                    $booking->slot->toPgTstzRange(),
                    $booking->status,
                ],
            );
        } catch (Throwable $error) {
            if (self::isExclusionViolation($error)) {
                throw CalendarProblems::slotConflict(
                    sprintf('Resource "%s" is already booked for the requested time slot.', $booking->resourceId),
                );
            }

            throw $error;
        }

        return $booking;
    }

    public function release(string $companyId, string $bookingId): ResourceBooking
    {
        $existing = $this->findBookingById($companyId, $bookingId, forUpdate: true)
            ?? throw CalendarProblems::fromCode('booking_not_found', 404, sprintf('Booking "%s" was not found.', $bookingId));

        $this->conn()->statement(
            "UPDATE calendar.resource_bookings SET status = 'cancelled' WHERE company_id = ?::uuid AND id = ?::uuid",
            [$companyId, $bookingId],
        );

        return new ResourceBooking(
            id: $existing->id,
            companyId: $existing->companyId,
            resourceId: $existing->resourceId,
            eventId: $existing->eventId,
            bookedByUserId: $existing->bookedByUserId,
            slot: $existing->slot,
            status: 'cancelled',
        );
    }

    private static function isExclusionViolation(Throwable $error): bool
    {
        if ($error instanceof QueryException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if ($sqlState === '23P01') {
                return true;
            }
            $prev = $error->getPrevious();
            if ($prev !== null && self::isExclusionViolation($prev)) {
                return true;
            }
        }

        if ($error instanceof PDOException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if ($sqlState === '23P01') {
                return true;
            }
        }

        return $error->getCode() === '23P01' || str_contains($error->getMessage(), '23P01');
    }

    private static function hydrateBooking(mixed $row): ResourceBooking
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;

        return new ResourceBooking(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            resourceId: (string) ($d['resource_id'] ?? ''),
            eventId: (string) ($d['event_id'] ?? ''),
            bookedByUserId: (string) ($d['booked_by_user_id'] ?? ''),
            slot: TimeSlotRange::fromIso8601(
                (string) ($d['starts_at_utc'] ?? '2026-01-01T00:00:00Z'),
                (string) ($d['ends_at_utc'] ?? '2026-01-01T01:00:00Z'),
            ),
            status: (string) ($d['status'] ?? 'confirmed'),
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
