<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\MeetingPairSync;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final class PgCalendarEventRepository implements CalendarEventStore, MeetingPairSync
{
    public function event(Connection $db, string $id, bool $lock = false): object
    {
        return $this->events($db)->where('id', $id)
            ->when($lock, static fn (Builder $query) => $query->lock('FOR UPDATE NOWAIT'))
            ->first() ?? throw CalendarProblems::missing();
    }

    public function save(Connection $db, string $company, string $id, array $fields): object
    {
        $fields['updated_at'] = $db->raw('pg_catalog.clock_timestamp()');
        $row = $this->events($db)->where(['id' => $id, 'company_id' => $company]);
        if ($row->exists()) {
            $row->update($fields);
        } else {
            $this->events($db)->insert(['id' => $id, 'company_id' => $company] + $fields);
        }

        return $this->event($db, $id);
    }

    public function window(Connection $db, string $calendar, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        return $db->table('office_ops.cal_event_instances as i')->useWritePdo()
            ->join('office_ops.cal_events as e', 'e.id', '=', 'i.event_id')
            ->leftJoin('office_ops.cal_event_overrides as o', 'o.id', '=', 'i.override_id')
            ->where('i.calendar_id', $calendar)->where('i.status', '<>', 'cancelled')
            ->whereRaw("i.slot && pg_catalog.tstzrange(?::timestamptz, ?::timestamptz, '[)')",
                [$from->format(DATE_ATOM), $until->format(DATE_ATOM)])
            ->orderBy('i.starts_at')->orderBy('i.id')->limit(1000)
            ->selectRaw("i.event_id AS id, coalesce(o.changes->>'title', e.title) AS title,
                coalesce(o.changes->>'visibility', e.visibility) AS visibility, i.starts_at, i.ends_at, i.status, i.transparency")
            ->get()->all();
    }

    public function beyondHorizon(Connection $db, string $calendar, DateTimeImmutable $until): array
    {
        $items = $this->events($db)->where('calendar_id', $calendar)->where('status', '<>', 'cancelled')
            ->where('dtstart_utc', '<', $until->format(DATE_ATOM))
            ->where('materialized_until', '<', $until->format(DATE_ATOM))->orderBy('id')->limit(101)->get();
        if ($items->count() > 100) {
            throw CalendarProblems::invalid('The calendar window requires too many deferred recurrences.');
        }

        return $items->all();
    }

    public function replaceFuture(Connection $db, object $event, DateTimeImmutable $from, array $instances): void
    {
        $table = $db->table('office_ops.cal_event_instances');
        (clone $table)->where('event_id', $event->id)->where('recurrence_id_utc', '>=', $from->format(DATE_ATOM))->delete();
        foreach (array_chunk($instances, 100) as $chunk) {
            $table->insert(array_map(static function (array $entry) use ($event): array {
                return [
                    'company_id' => $event->company_id, 'calendar_id' => $event->calendar_id, 'event_id' => $event->id,
                    'override_id' => $entry['override_id'], 'starts_at' => $entry['start']->format(DATE_ATOM),
                    'ends_at' => $entry['end']->format(DATE_ATOM), 'recurrence_id_utc' => $entry['recurrence']->format(DATE_ATOM),
                    'status' => $entry['status'], 'transparency' => $entry['transparency'],
                    'buffered_slot' => sprintf('[%s,%s)', $entry['buffer_start']->format(DATE_ATOM), $entry['buffer_end']->format(DATE_ATOM)),
                ];
            }, $chunk));
        }
    }

    public function overrides(Connection $db, string $id): array
    {
        return $db->table('office_ops.cal_event_overrides')->useWritePdo()->where('event_id', $id)->get()->all();
    }

    public function override(Connection $db, object $event, DateTimeImmutable $occurrence, string $local, array $fields): void
    {
        $cancelled = ($fields['status'] ?? '') === 'cancelled';
        $db->table('office_ops.cal_event_overrides')->upsert([[
            'company_id' => $event->company_id, 'event_id' => $event->id, 'recurrence_id_utc' => $occurrence->format(DATE_ATOM),
            'recurrence_id_local' => $local, 'override_kind' => $cancelled ? 'cancelled' : 'modified',
            'overridden_fields' => '{'.implode(',', array_keys($fields)).'}',
            'changes' => json_encode((object) $fields, JSON_THROW_ON_ERROR),
        ]], ['event_id', 'recurrence_id_utc'], ['recurrence_id_local', 'override_kind', 'overridden_fields', 'changes']);
    }

    public function replaceOverrides(Connection $db, object $event, array $overrides): void
    {
        $table = $db->table('office_ops.cal_event_overrides')->where(['event_id' => $event->id, 'company_id' => $event->company_id]);
        $table->whereNotIn('recurrence_id_utc', array_column($overrides, 'recurrence_id'))->delete();
        foreach ($overrides as $exception) {
            $this->override($db, $event, new DateTimeImmutable($exception['recurrence_id']),
                $exception['recurrence_local'], $exception['changes']);
        }
    }

    public function moveOverrides(Connection $db, object $event, string $newId, DateTimeImmutable $from): void
    {
        $db->table('office_ops.cal_event_overrides')->where('event_id', $event->id)
            ->where('recurrence_id_utc', '>=', $from->format(DATE_ATOM))->update(['event_id' => $newId]);
    }

    public function respond(Connection $db, string $company, string $id, string $actor, string $status): bool
    {
        return $db->table('office_ops.cal_attendees')->where([
            'company_id' => $company, 'event_id' => $id, 'user_id' => $actor, 'attendee_type' => 'user',
        ])->whereNull('override_id')->update(['partstat' => $status]) > 0;
    }

    public function lock(Connection $db, string $eventId): object
    {
        $key = unpack('N', hash('sha256', strtolower($eventId), true))[1];
        $signed = $key > 2147483647 ? $key - 4294967296 : $key;
        if ($db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(9010, ?::integer)', [$signed], false) !== true) {
            throw CalendarProblems::contention();
        }

        return $this->event($db, $eventId, true);
    }

    public function link(Connection $db, string $company, string $eventId, string $activityId): void
    {
        $this->events($db)->where(['company_id' => $company, 'id' => $eventId])->update(['paired_crm_activity_id' => $activityId]);
    }

    private function events(Connection $db): Builder
    {
        return $db->table('office_ops.cal_events')->useWritePdo();
    }
}
