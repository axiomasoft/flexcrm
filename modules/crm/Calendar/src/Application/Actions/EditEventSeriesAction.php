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
        $matches = $this->recurrence->expand($event->dtstart_local, $event->timezone, $event->rrule, $at, $at->modify('+1 second'));
        if ($matches === []) {
            throw CalendarProblems::missing('The requested occurrence does not belong to this event series.');
        }
        $split = $this->recurrence->split($event->dtstart_local, $event->timezone, $event->rrule, $at);
        $id = (string) Str::uuid7();
        $before = $this->events->save($db, $event->company_id, $event->id, ['rrule' => $split['previous_rule']]);
        $copyKeys = ['calendar_id', 'title', 'description', 'status', 'visibility',
            'transparency', 'timezone', 'duration_seconds', 'all_day_days', 'subject_ref',
            'tzdata_version', 'buffer_before_minutes', 'buffer_after_minutes', 'booking_type_id', 'ical_data'];
        $fields = array_intersect_key((array) $event, array_flip($copyKeys));
        $utcOffset = isset($changes['utc_offset_minutes']) ? (int) $changes['utc_offset_minutes'] : null;
        unset($changes['utc_offset_minutes']);
        if (array_key_exists('all_day_days', $changes) && $changes['all_day_days'] !== null) {
            unset($fields['duration_seconds']);
        } elseif (array_key_exists('duration_seconds', $changes) && $changes['duration_seconds'] !== null) {
            $changes['all_day_days'] = null;
        }
        $fields = $changes + $fields;
        $localStart = (string) ($fields['dtstart_local'] ?? $split['following_local']);
        $zone = (string) $fields['timezone'];
        if (isset($fields['all_day_days']) && $fields['all_day_days'] !== null) {
            $range = $this->recurrence->allDayRange($localStart, $zone, (int) $fields['all_day_days']);
            $startFields = [
                'dtstart_local' => $range['local_start'],
                'dtstart_utc' => $range['start_utc']->format(DATE_ATOM),
                'duration_seconds' => $range['duration_seconds'],
                'dst_adjusted' => $range['dst_adjusted'],
            ];
        } else {
            $start = $this->recurrence->start($localStart, $zone, $utcOffset);
            $startFields = [
                'dtstart_local' => $start['local'],
                'dtstart_utc' => $start['utc']->format(DATE_ATOM),
                'dst_adjusted' => $start['dst_adjusted'],
            ];
        }
        $next = $this->events->save($db, $event->company_id, $id, $startFields + [
            'ical_uid' => $id, 'series_root_id' => $event->series_root_id ?? $event->id,
            'split_from_event_id' => $event->id,
        ] + $changes + ['rrule' => $split['following_rule']] + $fields);
        $attendees = array_map(
            static fn (object $row): string => (string) $row->user_id,
            $this->events->attendees($db, $event->company_id, $event->id),
        );
        if ($attendees !== []) {
            $this->events->syncAttendees($db, $event->company_id, $next->id, $attendees);
        }
        $this->events->moveOverrides($db, $event, $next->id, $at);
        $now = new DateTimeImmutable();
        $this->materialize->execute($db, $before, $now, false);
        $this->materialize->execute($db, $next, $now, false);

        return $next;
    }

    private function override(Connection $db, object $event, DateTimeImmutable $at, array $changes): object
    {
        $matches = $this->recurrence->expand($event->dtstart_local, $event->timezone, $event->rrule, $at, $at->modify('+1 second'));
        if ($matches === []) {
            throw CalendarProblems::missing('The requested occurrence does not belong to this event series.');
        }
        if (array_key_exists('rrule', $changes)) {
            throw CalendarProblems::invalid('The selected recurrence does not accept that edit.');
        }
        if (isset($changes['all_day_days']) && $changes['all_day_days'] !== null) {
            $this->recurrence->allDayRange(
                (string) ($changes['dtstart_local'] ?? $matches[0]['local']),
                (string) ($changes['timezone'] ?? $event->timezone),
                (int) $changes['all_day_days'],
            );
            unset($changes['duration_seconds']);
        } elseif (isset($changes['dtstart_local']) || isset($changes['utc_offset_minutes'])) {
            $this->recurrence->start(
                (string) ($changes['dtstart_local'] ?? $matches[0]['local']),
                (string) ($changes['timezone'] ?? $event->timezone),
                isset($changes['utc_offset_minutes']) ? (int) $changes['utc_offset_minutes'] : null,
            );
        }
        foreach ($this->events->overrides($db, $event->id) as $override) {
            if (new DateTimeImmutable($override->recurrence_id_utc) == $at) {
                $existing = json_decode($override->changes, true, flags: JSON_THROW_ON_ERROR);
                if (array_key_exists('all_day_days', $changes) && $changes['all_day_days'] !== null) {
                    unset($existing['duration_seconds']);
                } elseif (array_key_exists('duration_seconds', $changes) && $changes['duration_seconds'] !== null) {
                    unset($existing['all_day_days']);
                }
                $changes += $existing;
                break;
            }
        }
        $this->events->override($db, $event, $at, $matches[0]['local'], $changes);
        $updated = $this->events->bumpVersion($db, $event->company_id, $event->id);
        $this->materialize->execute($db, $updated, new DateTimeImmutable(), false);

        return $updated;
    }
}
