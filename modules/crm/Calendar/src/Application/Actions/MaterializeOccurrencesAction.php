<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use Illuminate\Database\Connection;

final readonly class MaterializeOccurrencesAction
{
    public function __construct(private CalendarEventStore $events, private RecurrenceEngine $recurrence) {}

    public function execute(Connection $db, object $event, DateTimeImmutable $now, bool $futureOnly): void
    {
        $version = $this->recurrence->tzdataVersion($event->timezone);
        $start = new DateTimeImmutable($event->dtstart_utc);
        $versionChanged = $event->tzdata_version !== $version;
        if ($versionChanged && $start >= $now) {
            $allDayDays = isset($event->all_day_days) ? (int) $event->all_day_days : null;
            if ($allDayDays !== null) {
                $range = $this->recurrence->allDayRange($event->dtstart_local, $event->timezone, $allDayDays);
                $event = $this->events->save($db, $event->company_id, $event->id, [
                    'dtstart_utc' => $range['start_utc']->format(DATE_ATOM),
                    'duration_seconds' => $range['duration_seconds'],
                    'dst_adjusted' => $range['dst_adjusted'],
                ]);
            } else {
                $offset = $event->rrule === null
                    ? $this->recurrence->utcOffsetMinutes($start, $event->timezone)
                    : null;
                $resolved = $this->recurrence->start($event->dtstart_local, $event->timezone, $offset);
                $event = $this->events->save($db, $event->company_id, $event->id, [
                    'dtstart_utc' => $resolved['utc']->format(DATE_ATOM), 'dst_adjusted' => $resolved['dst_adjusted'],
                ]);
            }
        }
        $from = $futureOnly ? $now : $now->modify('-30 days');
        $until = $now->modify('+366 days');
        if (!$futureOnly && ($event->rrule === null || $event->rrule === '')) {
            if ($start < $from) {
                $from = $start;
            }
            $singleEnd = $start->modify('+1 second');
            if ($singleEnd > $until) {
                $until = $singleEnd;
            }
        }
        if ($futureOnly && !$versionChanged && ($event->materialized_until ?? null) !== null) {
            $from = max($from, new DateTimeImmutable($event->materialized_until));
        }
        if ($from >= $until) {
            return;
        }
        $this->events->replaceFuture($db, $event, $from, $this->instances($db, $event, $from, $until));
        $this->events->save($db, $event->company_id, $event->id, [
            'materialized_until' => $until->format(DATE_ATOM), 'tzdata_version' => $version,
        ]);
    }

    public function instances(Connection $db, object $event, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        if ($event->status === 'cancelled') {
            return [];
        }
        $explicitOffset = $event->rrule === null && !isset($event->all_day_days)
            ? $this->recurrence->utcOffsetMinutes(new DateTimeImmutable($event->dtstart_utc), $event->timezone)
            : null;
        $occurrences = $this->recurrence->expand(
            $event->dtstart_local,
            $event->timezone,
            $event->rrule,
            $from,
            $until,
            $explicitOffset,
        );
        $overrides = [];
        foreach ($this->events->overrides($db, $event->id) as $override) {
            $overrides[$override->recurrence_id_local] = $override;
        }
        $instances = [];
        foreach ($occurrences as $occurrence) {
            $instance = $this->instance($event, $occurrence, $overrides[$occurrence['local']] ?? null);
            if ($instance !== null) {
                $instances[] = $instance;
            }
        }

        return $instances;
    }

    private function instance(object $event, array $occurrence, ?object $override): ?array
    {
        if ($override?->override_kind === 'cancelled') {
            return null;
        }
        $recurrence = $occurrence['utc'];
        $changes = $override ? json_decode($override->changes, true, flags: JSON_THROW_ON_ERROR) : [];
        $zone = (string) ($changes['timezone'] ?? $event->timezone);
        $allDayDays = array_key_exists('all_day_days', $changes)
            ? ($changes['all_day_days'] !== null ? (int) $changes['all_day_days'] : null)
            : (isset($event->all_day_days) && !array_key_exists('duration_seconds', $changes) ? (int) $event->all_day_days : null);

        if ($allDayDays !== null) {
            $localBase = (string) ($changes['dtstart_local'] ?? $occurrence['local']);
            $range = $this->recurrence->allDayRange($localBase, $zone, $allDayDays);
            $start = $range['start_utc'];
            $end = $range['end_utc'];
            $utcOffsetMinutes = $range['utc_offset_minutes'];
            $dstAdjusted = $range['dst_adjusted'];
        } else {
            if (isset($changes['dtstart_local'])) {
                $resolved = $this->recurrence->start(
                    (string) $changes['dtstart_local'],
                    $zone,
                    isset($changes['utc_offset_minutes']) ? (int) $changes['utc_offset_minutes'] : null,
                );
                $start = $resolved['utc'];
                $utcOffsetMinutes = $resolved['utc_offset_minutes'];
                $dstAdjusted = $resolved['dst_adjusted'];
            } else {
                $start = $recurrence;
                $utcOffsetMinutes = (int) ($occurrence['utc_offset_minutes'] ?? $this->recurrence->utcOffsetMinutes($start, $zone));
                $dstAdjusted = (bool) ($occurrence['dst_adjusted'] ?? false);
            }
            $duration = (int) ($changes['duration_seconds'] ?? $event->duration_seconds);
            if ($duration < 1 || $duration > 31622400) {
                throw CalendarProblems::invalid();
            }
            $end = $start->modify('+'.$duration.' seconds');
        }

        return [
            'override_id' => $override?->id, 'recurrence' => $recurrence, 'start' => $start, 'end' => $end,
            'buffer_start' => $start->modify('-'.($changes['buffer_before_minutes'] ?? $event->buffer_before_minutes).' minutes'),
            'buffer_end' => $end->modify('+'.($changes['buffer_after_minutes'] ?? $event->buffer_after_minutes).' minutes'),
            'status' => $changes['status'] ?? $event->status, 'transparency' => $changes['transparency'] ?? $event->transparency,
            'title' => $changes['title'] ?? $event->title, 'visibility' => $changes['visibility'] ?? $event->visibility,
            'all_day_days' => $allDayDays,
            'utc_offset_minutes' => $utcOffsetMinutes,
            'dst_adjusted' => $dstAdjusted,
        ];
    }
}
