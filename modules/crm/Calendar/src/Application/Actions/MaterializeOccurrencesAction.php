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
            $resolved = $this->recurrence->start($event->dtstart_local, $event->timezone);
            $event = $this->events->save($db, $event->company_id, $event->id, [
                'dtstart_utc' => $resolved['utc']->format(DATE_ATOM), 'dst_adjusted' => $resolved['dst_adjusted'],
            ]);
        }
        $from = $futureOnly ? $now : $now->modify('-30 days');
        $until = $now->modify('+366 days');
        if ($futureOnly && !$versionChanged && $event->materialized_until !== null) {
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
        $occurrences = $this->recurrence->expand($event->dtstart_local, $event->timezone, $event->rrule, $from, $until);
        $overrides = [];
        foreach ($this->events->overrides($db, $event->id) as $override) {
            $overrides[$override->recurrence_id_local] = $override;
        }
        $instances = [];
        foreach ($occurrences as $occurrence) {
            $instance = $this->instance($event, $occurrence['utc'], $overrides[$occurrence['local']] ?? null);
            if ($instance !== null) {
                $instances[] = $instance;
            }
        }

        return $instances;
    }

    private function instance(object $event, DateTimeImmutable $recurrence, ?object $override): ?array
    {
        if ($override?->override_kind === 'cancelled') {
            return null;
        }
        $changes = $override ? json_decode($override->changes, true, flags: JSON_THROW_ON_ERROR) : [];
        $start = isset($changes['dtstart_local'])
            ? $this->recurrence->start($changes['dtstart_local'], $changes['timezone'] ?? $event->timezone)['utc'] : $recurrence;
        $duration = (int) ($changes['duration_seconds'] ?? $event->duration_seconds);
        if ($duration < 1 || $duration > 31622400) {
            throw CalendarProblems::invalid();
        }
        $end = $start->modify('+'.$duration.' seconds');

        return [
            'override_id' => $override?->id, 'recurrence' => $recurrence, 'start' => $start, 'end' => $end,
            'buffer_start' => $start->modify('-'.($changes['buffer_before_minutes'] ?? $event->buffer_before_minutes).' minutes'),
            'buffer_end' => $end->modify('+'.($changes['buffer_after_minutes'] ?? $event->buffer_after_minutes).' minutes'),
            'status' => $changes['status'] ?? $event->status, 'transparency' => $changes['transparency'] ?? $event->transparency,
            'title' => $changes['title'] ?? $event->title, 'visibility' => $changes['visibility'] ?? $event->visibility,
        ];
    }
}
