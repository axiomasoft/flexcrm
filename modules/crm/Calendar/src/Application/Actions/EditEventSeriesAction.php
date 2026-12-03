<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class EditEventSeriesAction
{
    public function __construct(private CalendarEventStore $events, private RecurrenceEngine $recurrence,
        private MaterializeOccurrencesAction $materialize) {}

    public function execute(Connection $db, object $event, string $mode, DateTimeImmutable $at, array $changes): object
    {
        if ($event->rrule === null) {
            throw CalendarProblems::invalid('An occurrence edit requires a recurring event.');
        }
        if ($mode === 'this_only') {
            return $this->override($db, $event, $at, $changes);
        }
        $split = $this->recurrence->split($event->dtstart_local, $event->timezone, $event->rrule, $at);
        $id = (string) Str::uuid7();
        $before = $this->events->save($db, $event->company_id, $event->id, ['rrule' => $split['previous_rule']]);
        $fields = array_intersect_key((array) $event, array_flip(['calendar_id', 'title', 'description', 'status', 'visibility',
            'transparency', 'timezone', 'duration_seconds', 'tzdata_version', 'buffer_before_minutes', 'buffer_after_minutes', 'booking_type_id', 'ical_data']));
        $fields = $changes + $fields;
        $start = $this->recurrence->start($fields['dtstart_local'] ?? $split['following_local'], $fields['timezone']);
        $next = $this->events->save($db, $event->company_id, $id, [
            'dtstart_local' => $start['local'], 'dtstart_utc' => $start['utc']->format(DATE_ATOM),
            'dst_adjusted' => $start['dst_adjusted'], 'ical_uid' => $id, 'series_root_id' => $event->series_root_id ?? $event->id,
            'split_from_event_id' => $event->id,
        ] + $changes + ['rrule' => $split['following_rule']] + $fields);
        $this->events->moveOverrides($db, $event, $next->id, $at);
        $now = new DateTimeImmutable();
        $this->materialize->execute($db, $before, $now, false);
        $this->materialize->execute($db, $next, $now, false);

        return $next;
    }

    private function override(Connection $db, object $event, DateTimeImmutable $at, array $changes): object
    {
        $matches = $this->recurrence->expand($event->dtstart_local, $event->timezone, $event->rrule, $at, $at->modify('+1 second'));
        if ($matches === [] || array_key_exists('rrule', $changes)) {
            throw CalendarProblems::invalid('The selected recurrence does not accept that edit.');
        }
        foreach ($this->events->overrides($db, $event->id) as $override) {
            if (new DateTimeImmutable($override->recurrence_id_utc) == $at) {
                $changes += json_decode($override->changes, true, flags: JSON_THROW_ON_ERROR);
                break;
            }
        }
        $this->events->override($db, $event, $at, $matches[0]['local'], $changes);
        $this->materialize->execute($db, $event, new DateTimeImmutable(), false);

        return $event;
    }
}
