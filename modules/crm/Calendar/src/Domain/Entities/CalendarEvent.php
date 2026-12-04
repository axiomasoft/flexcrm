<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

use DateTimeImmutable;

/**
 * Calendar event entity (`calendar.events`) carrying CalDAV echo-loop suppression metadata
 * (`ical_sequence`, `origin_mutation_hash`) and optional paired CRM `subject_ref`.
 */
final readonly class CalendarEvent
{
    /**
     * @param list<array{type: string, user_id?: ?string, email?: ?string, partstat: string}> $attendees
     * @param list<int> $valarmOffsetMinutes
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $calendarId,
        public string $icalUid,
        public string $title,
        public ?string $description,
        public DateTimeImmutable $startsAtUtc,
        public DateTimeImmutable $endsAtUtc,
        public string $timezone = 'Europe/Moscow',
        public string $status = 'confirmed',
        public string $transparency = 'opaque',
        public string $visibility = 'default',
        public ?string $rrule = null,
        public int $icalSequence = 0,
        public ?string $originMutationHash = null,
        public ?string $subjectRef = null,
        public array $attendees = [],
        public array $valarmOffsetMinutes = [],
        public int $version = 1,
    ) {}
}
