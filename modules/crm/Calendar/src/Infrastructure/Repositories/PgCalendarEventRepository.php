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
    private const array METADATA_ONLY_FIELDS = [
        'materialized_until',
        'tzdata_version',
        'ical_object_uri',
        'ical_data',
    ];

    public function event(Connection $db, string $id, bool $lock = false): object
    {
        return $this->events($db)->where('id', $id)
            ->when($lock, static fn (Builder $query) => $query->lock('FOR UPDATE NOWAIT'))
            ->first() ?? throw CalendarProblems::missing();
    }

    public function save(Connection $db, string $company, string $id, array $fields): object
    {
        $isV2 = $this->hasV2Events($db);
        $fields['updated_at'] = $db->raw('pg_catalog.clock_timestamp()');
        if ($isV2 && isset($fields['dtstart_utc'])) {
            $fields['starts_at_utc'] = $fields['dtstart_utc'];
            if (isset($fields['duration_seconds']) && !isset($fields['ends_at_utc'])) {
                $start = new DateTimeImmutable((string) $fields['dtstart_utc']);
                $fields['ends_at_utc'] = $start->modify('+'.((int) $fields['duration_seconds']).' seconds')->format(DATE_ATOM);
            }
        }
        $row = $this->events($db)->where(['id' => $id, 'company_id' => $company]);
        if ($row->exists()) {
            $isMetadataOnly = array_diff(
                array_keys($fields),
                [...self::METADATA_ONLY_FIELDS, 'updated_at'],
            ) === [];
            if ($isV2 && !$isMetadataOnly && !array_key_exists('version', $fields)) {
                $fields['version'] = $db->raw('COALESCE(version, 1) + 1');
            }
            if ($isV2 && !isset($fields['ends_at_utc']) && isset($fields['duration_seconds'])) {
                $existing = $this->events($db)->where(['id' => $id, 'company_id' => $company])->first(['dtstart_utc']);
                if ($existing !== null && isset($existing->dtstart_utc)) {
                    $start = new DateTimeImmutable((string) $existing->dtstart_utc);
                    $fields['starts_at_utc'] = $start->format(DATE_ATOM);
                    $fields['ends_at_utc'] = $start->modify('+'.((int) $fields['duration_seconds']).' seconds')->format(DATE_ATOM);
                }
            }
            $row->update($fields);
        } else {
            if ($isV2 && !array_key_exists('version', $fields)) {
                $fields['version'] = 1;
            }
            $this->events($db)->insert(['id' => $id, 'company_id' => $company] + $fields);
        }

        return $this->event($db, $id);
    }

    public function window(Connection $db, string $calendar, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $eventsTable = $this->eventsTable($db);
        $instancesTable = $this->instancesTable($db);
        $overridesTable = $this->overridesTable($db);

        return $db->table($instancesTable.' as i')->useWritePdo()
            ->join($eventsTable.' as e', 'e.id', '=', 'i.event_id')
            ->leftJoin($overridesTable.' as o', 'o.id', '=', 'i.override_id')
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
        $table = $db->table($this->instancesTable($db));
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
        return $db->table($this->overridesTable($db))->useWritePdo()->where('event_id', $id)->get()->all();
    }

    public function override(Connection $db, object $event, DateTimeImmutable $occurrence, string $local, array $fields): void
    {
        $cancelled = ($fields['status'] ?? '') === 'cancelled';
        $db->table($this->overridesTable($db))->upsert([[
            'company_id' => $event->company_id, 'event_id' => $event->id, 'recurrence_id_utc' => $occurrence->format(DATE_ATOM),
            'recurrence_id_local' => $local, 'override_kind' => $cancelled ? 'cancelled' : 'modified',
            'overridden_fields' => '{'.implode(',', array_keys($fields)).'}',
            'changes' => json_encode((object) $fields, JSON_THROW_ON_ERROR),
        ]], ['event_id', 'recurrence_id_utc'], ['recurrence_id_local', 'override_kind', 'overridden_fields', 'changes']);
    }

    public function replaceOverrides(Connection $db, object $event, array $overrides): void
    {
        $table = $db->table($this->overridesTable($db))->where(['event_id' => $event->id, 'company_id' => $event->company_id]);
        $table->whereNotIn('recurrence_id_utc', array_column($overrides, 'recurrence_id'))->delete();
        foreach ($overrides as $exception) {
            $this->override($db, $event, new DateTimeImmutable($exception['recurrence_id']),
                $exception['recurrence_local'], $exception['changes']);
        }
    }

    public function moveOverrides(Connection $db, object $event, string $newId, DateTimeImmutable $from): void
    {
        $db->table($this->overridesTable($db))->where('event_id', $event->id)
            ->where('recurrence_id_utc', '>=', $from->format(DATE_ATOM))->update(['event_id' => $newId]);
    }

    public function respond(Connection $db, string $company, string $id, string $actor, string $status): bool
    {
        $updated = $db->table($this->attendeesTable($db))->where([
            'company_id' => $company, 'event_id' => $id, 'user_id' => $actor, 'attendee_type' => 'user',
        ])->whereNull('override_id')->update(['partstat' => $status]) > 0;

        if ($updated && $this->hasV2Events($db)) {
            $this->syncAttendeesJson($db, $company, $id);
        }

        return $updated;
    }

    public function syncAttendees(Connection $db, string $company, string $eventId, array $userIds): array
    {
        $normalized = array_values(array_unique(array_map(static fn (string $u): string => strtolower(trim($u)), $userIds)));
        $table = $this->attendeesTable($db);
        $base = $db->table($table)->useWritePdo()->where([
            'company_id' => $company,
            'event_id' => $eventId,
            'attendee_type' => 'user',
        ])->whereNull('override_id');

        $existing = (clone $base)->pluck('partstat', 'user_id')->all();
        if ($normalized === []) {
            (clone $base)->delete();
        } else {
            (clone $base)->whereNotIn('user_id', $normalized)->delete();
            foreach ($normalized as $userId) {
                if (!array_key_exists($userId, $existing)) {
                    $db->table($table)->insert([
                        'company_id' => $company,
                        'event_id' => $eventId,
                        'attendee_type' => 'user',
                        'user_id' => $userId,
                        'role' => 'required',
                        'partstat' => 'needs_action',
                    ]);
                }
            }
        }

        if ($this->hasV2Events($db)) {
            $this->syncAttendeesJson($db, $company, $eventId);
        }

        return $normalized;
    }

    public function attendees(Connection $db, string $company, string $eventId): array
    {
        return $db->table($this->attendeesTable($db))->useWritePdo()
            ->where([
                'company_id' => $company,
                'event_id' => $eventId,
                'attendee_type' => 'user',
            ])
            ->whereNull('override_id')
            ->orderBy('user_id')
            ->get(['user_id', 'partstat'])
            ->all();
    }

    public function isAttendee(Connection $db, string $company, string $eventId, string $actorId): bool
    {
        return $db->table($this->attendeesTable($db))->useWritePdo()
            ->where([
                'company_id' => $company,
                'event_id' => $eventId,
                'user_id' => $actorId,
                'attendee_type' => 'user',
            ])
            ->whereNull('override_id')
            ->exists();
    }

    public function bumpVersion(Connection $db, string $company, string $id): object
    {
        $update = ['updated_at' => $db->raw('pg_catalog.clock_timestamp()')];
        if ($this->hasV2Events($db)) {
            $update['version'] = $db->raw('COALESCE(version, 1) + 1');
        }
        $this->events($db)->where(['company_id' => $company, 'id' => $id])->update($update);

        return $this->event($db, $id);
    }

    public function activeBookingResourceId(Connection $db, string $company, string $eventId): ?string
    {
        $table = $this->hasV2Events($db) ? 'calendar.resource_bookings' : 'office_ops.cal_resource_bookings';
        $resourceId = $db->table($table)->useWritePdo()
            ->where(['company_id' => $company, 'event_id' => $eventId])
            ->whereIn('status', ['held', 'confirmed'])
            ->orderBy('id')
            ->value('resource_id');

        return is_string($resourceId) ? $resourceId : null;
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

    private function syncAttendeesJson(Connection $db, string $company, string $eventId): void
    {
        $rows = $this->attendees($db, $company, $eventId);
        $json = array_map(
            static fn (object $row): array => [
                'type' => 'user',
                'user_id' => (string) $row->user_id,
                'partstat' => (string) $row->partstat,
            ],
            $rows,
        );
        $db->table('calendar.events')
            ->where(['company_id' => $company, 'id' => $eventId])
            ->update(['attendees_json' => json_encode($json, JSON_THROW_ON_ERROR)]);
    }

    private function events(Connection $db): Builder
    {
        return $db->table($this->eventsTable($db))->useWritePdo();
    }

    private function eventsTable(Connection $db): string
    {
        return $this->hasV2Events($db) ? 'calendar.events' : 'office_ops.cal_events';
    }

    private function instancesTable(Connection $db): string
    {
        return $this->hasV2Events($db) ? 'calendar.event_instances' : 'office_ops.cal_event_instances';
    }

    private function overridesTable(Connection $db): string
    {
        return $this->hasV2Events($db) ? 'calendar.event_overrides' : 'office_ops.cal_event_overrides';
    }

    private function attendeesTable(Connection $db): string
    {
        return $this->hasV2Events($db) ? 'calendar.attendees' : 'office_ops.cal_attendees';
    }

    private function hasV2Events(Connection $db): bool
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.events') IS NOT NULL", [], false);
    }
}
