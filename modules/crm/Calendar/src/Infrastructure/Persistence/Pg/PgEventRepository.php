<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Entities\CalendarEvent;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 repository for `calendar.events` with OCC version fencing and `ical_sequence`.
 */
final readonly class PgEventRepository implements EventRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findById(string $companyId, string $eventId, bool $forUpdate = false): ?CalendarEvent
    {
        $sql = 'SELECT * FROM calendar.events WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->conn()->selectOne($sql, [$companyId, $eventId]);

        return $row !== null ? self::hydrate($row) : null;
    }

    public function listByRange(
        string $companyId,
        ?string $calendarId,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array {
        $sql = 'SELECT * FROM calendar.events
                WHERE company_id = ?::uuid
                  AND ends_at_utc > ?::timestamptz
                  AND starts_at_utc < ?::timestamptz';
        $bindings = [
            $companyId,
            $fromUtc->format(\DateTimeInterface::ATOM),
            $untilUtc->format(\DateTimeInterface::ATOM),
        ];

        if ($calendarId !== null) {
            $sql .= ' AND calendar_id = ?::uuid';
            $bindings[] = $calendarId;
        }

        $sql .= ' ORDER BY starts_at_utc ASC, id ASC';

        return array_map(self::hydrate(...), $this->conn()->select($sql, $bindings));
    }

    public function listBusyForCalendars(
        string $companyId,
        array $calendarIds,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array {
        if ($calendarIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($calendarIds), '?::uuid'));
        $sql = sprintf(
            "SELECT * FROM calendar.events
             WHERE company_id = ?::uuid
               AND calendar_id IN (%s)
               AND status <> 'cancelled'
               AND transparency = 'opaque'
               AND ends_at_utc > ?::timestamptz
               AND starts_at_utc < ?::timestamptz
             ORDER BY starts_at_utc ASC, id ASC",
            $placeholders,
        );

        $bindings = [
            $companyId,
            ...$calendarIds,
            $fromUtc->format(\DateTimeInterface::ATOM),
            $untilUtc->format(\DateTimeInterface::ATOM),
        ];

        return array_map(self::hydrate(...), $this->conn()->select($sql, $bindings));
    }

    public function create(CalendarEvent $event): CalendarEvent
    {
        $this->conn()->statement(
            'INSERT INTO calendar.events (
                id, company_id, calendar_id, ical_uid, title, description,
                starts_at_utc, ends_at_utc, timezone, status, transparency, visibility,
                rrule, ical_sequence, origin_mutation_hash, subject_ref, attendees_json,
                valarm_offsets_json, version
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?,
                ?::timestamptz, ?::timestamptz, ?, ?, ?, ?,
                ?, ?, ?, ?, ?::jsonb,
                ?::jsonb, ?
             )',
            [
                $event->id,
                $event->companyId,
                $event->calendarId,
                $event->icalUid,
                $event->title,
                $event->description,
                $event->startsAtUtc->format(\DateTimeInterface::ATOM),
                $event->endsAtUtc->format(\DateTimeInterface::ATOM),
                $event->timezone,
                $event->status,
                $event->transparency,
                $event->visibility,
                $event->rrule,
                $event->icalSequence,
                $event->originMutationHash,
                $event->subjectRef,
                json_encode($event->attendees, JSON_THROW_ON_ERROR),
                json_encode($event->valarmOffsetMinutes, JSON_THROW_ON_ERROR),
                $event->version,
            ],
        );

        return $event;
    }

    public function updateWithOcc(CalendarEvent $event, int $expectedVersion): CalendarEvent
    {
        $affected = $this->conn()->affectingStatement(
            'UPDATE calendar.events
             SET title = ?,
                 description = ?,
                 starts_at_utc = ?::timestamptz,
                 ends_at_utc = ?::timestamptz,
                 timezone = ?,
                 status = ?,
                 transparency = ?,
                 visibility = ?,
                 rrule = ?,
                 ical_sequence = ?,
                 origin_mutation_hash = ?,
                 subject_ref = ?,
                 attendees_json = ?::jsonb,
                 valarm_offsets_json = ?::jsonb,
                 version = version + 1,
                 updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = ?::uuid AND id = ?::uuid AND version = ?',
            [
                $event->title,
                $event->description,
                $event->startsAtUtc->format(\DateTimeInterface::ATOM),
                $event->endsAtUtc->format(\DateTimeInterface::ATOM),
                $event->timezone,
                $event->status,
                $event->transparency,
                $event->visibility,
                $event->rrule,
                $event->icalSequence,
                $event->originMutationHash,
                $event->subjectRef,
                json_encode($event->attendees, JSON_THROW_ON_ERROR),
                json_encode($event->valarmOffsetMinutes, JSON_THROW_ON_ERROR),
                $event->companyId,
                $event->id,
                $expectedVersion,
            ],
        );

        if ($affected !== 1) {
            throw CalendarProblems::fromCode(
                'calendar.version_conflict',
                409,
                sprintf('Event "%s" version conflict (expected v%d).', $event->id, $expectedVersion),
            );
        }

        return new CalendarEvent(
            id: $event->id,
            companyId: $event->companyId,
            calendarId: $event->calendarId,
            icalUid: $event->icalUid,
            title: $event->title,
            description: $event->description,
            startsAtUtc: $event->startsAtUtc,
            endsAtUtc: $event->endsAtUtc,
            timezone: $event->timezone,
            status: $event->status,
            transparency: $event->transparency,
            visibility: $event->visibility,
            rrule: $event->rrule,
            icalSequence: $event->icalSequence,
            originMutationHash: $event->originMutationHash,
            subjectRef: $event->subjectRef,
            attendees: $event->attendees,
            valarmOffsetMinutes: $event->valarmOffsetMinutes,
            version: $expectedVersion + 1,
        );
    }

    private static function hydrate(mixed $row): CalendarEvent
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        /** @var list<array{type: string, user_id?: ?string, email?: ?string, partstat: string}> $attendees */
        $attendees = is_string($d['attendees_json'] ?? null)
            ? (json_decode($d['attendees_json'], true) ?: [])
            : (is_array($d['attendees_json'] ?? null) ? $d['attendees_json'] : []);
        /** @var list<int> $valarms */
        $valarms = is_string($d['valarm_offsets_json'] ?? null)
            ? array_map(intval(...), json_decode($d['valarm_offsets_json'], true) ?: [])
            : (is_array($d['valarm_offsets_json'] ?? null) ? array_map(intval(...), $d['valarm_offsets_json']) : []);

        return new CalendarEvent(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            calendarId: (string) ($d['calendar_id'] ?? ''),
            icalUid: (string) ($d['ical_uid'] ?? ''),
            title: (string) ($d['title'] ?? ''),
            description: isset($d['description']) && is_string($d['description']) ? $d['description'] : null,
            startsAtUtc: new DateTimeImmutable((string) ($d['starts_at_utc'] ?? 'now')),
            endsAtUtc: new DateTimeImmutable((string) ($d['ends_at_utc'] ?? 'now')),
            timezone: (string) ($d['timezone'] ?? 'Europe/Moscow'),
            status: (string) ($d['status'] ?? 'confirmed'),
            transparency: (string) ($d['transparency'] ?? 'opaque'),
            visibility: (string) ($d['visibility'] ?? 'default'),
            rrule: isset($d['rrule']) && is_string($d['rrule']) ? $d['rrule'] : null,
            icalSequence: (int) ($d['ical_sequence'] ?? 0),
            originMutationHash: isset($d['origin_mutation_hash']) && is_string($d['origin_mutation_hash']) ? $d['origin_mutation_hash'] : null,
            subjectRef: isset($d['subject_ref']) && is_string($d['subject_ref']) ? $d['subject_ref'] : null,
            attendees: $attendees,
            valarmOffsetMinutes: $valarms,
            version: (int) ($d['version'] ?? 1),
        );
    }

    public function setAllDayDays(string $companyId, string $eventId, ?int $allDayDays): void
    {
        if ($allDayDays !== null && ($allDayDays < 1 || $allDayDays > 366)) {
            throw CalendarProblems::invalid('all_day_days must be between 1 and 366.');
        }

        $this->conn()->statement(
            'UPDATE calendar.events
             SET all_day_days = ?, updated_at = pg_catalog.clock_timestamp()
             WHERE company_id = ?::uuid AND id = ?::uuid',
            [$allDayDays, $companyId, $eventId],
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
