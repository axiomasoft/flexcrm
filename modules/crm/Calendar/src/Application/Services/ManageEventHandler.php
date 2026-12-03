<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Calendar\Application\Actions\EditEventSeriesAction;
use FlexCrm\Modules\Calendar\Application\Actions\MaterializeOccurrencesAction;
use FlexCrm\Modules\Calendar\Application\Actions\RecordCalendarChangeAction;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use FlexCrm\Modules\Sales\Contracts\MeetingActivitySync;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class ManageEventHandler
{
    private const array EVENT_FIELDS = [
        'id', 'calendar_id', 'title', 'description', 'status', 'visibility', 'transparency', 'timezone',
        'dtstart_local', 'dtstart_utc', 'duration_seconds', 'rrule', 'dst_adjusted', 'series_root_id',
        'split_from_event_id', 'paired_crm_activity_id', 'buffer_before_minutes', 'buffer_after_minutes',
    ];

    private const array INSTANCE_FIELDS = ['id', 'title', 'visibility', 'starts_at', 'ends_at', 'status', 'transparency'];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private CalendarQuery $calendars,
        private CalendarEventStore $events,
        private RecurrenceEngine $recurrence,
        private MaterializeOccurrencesAction $materialize,
        private EditEventSeriesAction $series,
        private CalendarWakeupScheduler $wakeups,
        private MeetingPairService $pairs,
        private RecordCalendarChangeAction $changes,
        private CaldavObjectStore $objects,
        private MeetingActivitySync $activities,
    ) {}

    public function save(?string $id, array $input): object
    {
        $grant = $this->access->prepare($id === null ? 'cal.event.create' : 'cal.event.edit',
            [...array_keys($input), 'crm_entity.id', 'crm_entity.type'], input: $input);
        $read = $this->readForMutation($grant);
        [$deal, $facts] = $this->dealProof($id, $input['crm_entity']['id'] ?? null, $grant);

        return $this->access->execute($grant, function (Connection $db) use ($id, $input, $deal, $facts, $read): object {
            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $event = $id !== null ? $this->events->event($db, $id) : null;
            $calendarId = $input['calendar_id'] ?? $event?->calendar_id ?? throw CalendarProblems::invalid();
            $this->calendars->calendar($db, $scope, $calendarId, CalendarAclResolver::EDIT);
            if ($event !== null) {
                if ($event->calendar_id !== $calendarId) {
                    throw CalendarProblems::invalid('An event cannot change calendars.');
                }
                $event = $this->pairs->lockEvent($db, $event->id);
                $this->calendars->calendar($db, $scope, $event->calendar_id, CalendarAclResolver::EDIT);
            }
            $mode = $input['scope'] ?? 'all';
            $at = $input['recurrence_id'] ?? null;
            $fields = array_diff_key($input, array_flip(['scope', 'recurrence_id', 'crm_entity', 'calendar_id', 'reminders']));
            if ($mode !== 'all') {
                if ($event === null || $at === null || $deal !== null || isset($input['reminders']) || $calendarId !== $event->calendar_id) {
                    throw CalendarProblems::invalid();
                }
                $updated = $this->series->execute($db, $event, $mode, new DateTimeImmutable($at), $fields);
                $this->schedule($db, $updated);
                if ($updated->id !== $event->id) {
                    $this->changes->execute($db, $this->events->event($db, $event->id), 'modified');
                    $this->changes->execute($db, $updated, $updated->status === 'cancelled' ? 'deleted' : 'added');
                } else {
                    $this->changes->execute($db, $updated, 'modified');
                }

                return $this->eventProjection($updated, $read);
            }
            if ($deal !== null && $this->activities->dealFacts($db, $deal, true) !== $facts) {
                throw CalendarProblems::contention();
            }
            if ($event?->paired_crm_activity_id !== null
                && $this->activities->linkedDeal($db, $event->paired_crm_activity_id) !== $deal) {
                throw CalendarProblems::contention();
            }
            $rule = array_key_exists('rrule', $fields) ? $fields['rrule'] : $event?->rrule;
            if ($rule !== null && $event !== null && $this->objects->hasActiveResourceBookings($db, $event)) {
                throw CalendarProblems::fromCode('cal.resource.recurring_not_supported_v1', 422, 'Recurring resource bookings are unavailable.');
            }
            $local = $fields['dtstart_local'] ?? $event?->dtstart_local ?? throw CalendarProblems::invalid();
            $zone = $fields['timezone'] ?? $event?->timezone ?? throw CalendarProblems::invalid();
            $start = $this->recurrence->start($local, $zone);
            $id ??= (string) Str::uuid7();
            $saved = $this->events->save($db, $company, $id, [
                'calendar_id' => $calendarId, 'dtstart_local' => $start['local'], 'timezone' => $zone,
                'dtstart_utc' => $start['utc']->format(DATE_ATOM), 'dst_adjusted' => $start['dst_adjusted'],
                'tzdata_version' => $this->recurrence->tzdataVersion($zone),
            ] + $fields + ($event === null ? ['ical_uid' => $id] : []));
            $this->materialize->execute($db, $saved, new DateTimeImmutable(), false);
            $this->schedule($db, $saved);
            $this->changes->execute($db, $saved, $saved->status === 'cancelled' ? 'deleted' : ($event === null ? 'added' : 'modified'),
                reminderUser: $scope->actorId, reminderOffsets: $input['reminders'] ?? null);
            if ($deal !== null) {
                $this->pairs->sync($db, $scope, $saved->id, $deal);
                $saved = $this->events->event($db, $id);
            }

            return $this->eventProjection($saved, $read);
        });
    }

    public function list(string $calendar, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        if ($from >= $until || $until->getTimestamp() - $from->getTimestamp() > 93 * 86400) {
            throw CalendarProblems::invalid('The event window must cover at most 93 days.');
        }
        $grant = $this->access->prepare('cal.event.view', self::INSTANCE_FIELDS, collection: true);

        return $this->access->execute($grant, function (Connection $db) use ($calendar, $from, $until, $grant): array {
            $row = $this->calendars->calendar($db, $this->database->scope(), $calendar, CalendarAclResolver::VIEW);

            $items = $this->events->window($db, $calendar, $from, $until);
            foreach ($this->events->beyondHorizon($db, $calendar, $until) as $event) {
                $start = max($from, new DateTimeImmutable($event->materialized_until));
                foreach ($this->materialize->instances($db, $event, $start, $until) as $instance) {
                    if (count($items) >= 1000) {
                        throw CalendarProblems::invalid('Too many calendar instances in the window.');
                    }
                    $items[] = (object) [
                        'id' => $event->id, 'title' => $instance['title'], 'visibility' => $instance['visibility'],
                        'starts_at' => $instance['start']->format(DATE_ATOM), 'ends_at' => $instance['end']->format(DATE_ATOM),
                        'status' => $instance['status'], 'transparency' => $instance['transparency'],
                    ];
                }
            }
            usort($items, static fn (object $a, object $b): int => new DateTimeImmutable($a->starts_at) <=> new DateTimeImmutable($b->starts_at));

            return array_map(function (object $event) use ($row, $grant): array {
                if ($row->access_rank < CalendarAclResolver::EDIT && in_array($event->visibility, ['private', 'confidential'], true)) {
                    unset($event->title);
                }

                return $this->fields->projectRead($grant->fields, array_intersect_key((array) $event, array_flip(self::INSTANCE_FIELDS)));
            }, $items);
        });
    }

    public function read(string $id): object
    {
        $grant = $this->access->prepare('cal.event.view', self::EVENT_FIELDS);

        return $this->access->execute($grant, function (Connection $db) use ($id, $grant): object {
            $event = $this->events->event($db, $id);
            $calendar = $this->calendars->calendar($db, $this->database->scope(), $event->calendar_id, CalendarAclResolver::VIEW);
            if ($calendar->access_rank < CalendarAclResolver::EDIT && in_array($event->visibility, ['private', 'confidential'], true)) {
                unset($event->title, $event->description, $event->paired_crm_activity_id);
            }

            return $this->eventProjection($event, $grant);
        });
    }

    public function respond(string $id, string $status): void
    {
        $grant = $this->access->prepare('cal.event.respond', ['partstat'], input: ['partstat' => $status]);
        $this->access->execute($grant, function (Connection $db) use ($id, $status): void {
            $scope = $this->database->scope();
            if (!$this->events->respond($db, $scope->scopeId ?? throw CalendarProblems::denied(), $id,
                $scope->actorId ?? throw CalendarProblems::denied(), $status)) {
                throw CalendarProblems::missing();
            }
        });
    }

    private function dealProof(?string $eventId, ?string $requested, PreparedAuthorization $calendar): array
    {
        [$deal, $facts] = $this->database->run(function () use ($eventId, $requested): array {
            $db = $this->database->connection();
            $existing = $eventId === null ? null : $this->events->event($db, $eventId);
            if ($existing !== null) {
                $this->calendars->calendar($db, $this->database->scope(), $existing->calendar_id, CalendarAclResolver::EDIT);
            }
            $deal = $requested;
            if ($existing?->paired_crm_activity_id !== null) {
                $deal ??= $this->activities->linkedDeal($db, $existing->paired_crm_activity_id) ?? throw CalendarProblems::missing();
            }

            return [$deal, $deal === null ? null : $this->activities->dealFacts($db, $deal)];
        });
        if ($deal === null) {
            return [null, null];
        }
        if (($facts['company_id'] ?? null) !== $calendar->companyId) {
            throw CalendarProblems::fromCode('cross_company_pairing_forbidden', 422, 'The meeting and CRM record must belong to the same company.');
        }
        $crm = $this->access->prepare('crm.deal.edit', [], input: [], resource: $facts);
        $this->assertSameAuthority($calendar, $crm);

        return [$deal, $facts];
    }

    private function readForMutation(PreparedAuthorization $write): ?PreparedAuthorization
    {
        try {
            $read = $this->access->prepare('cal.event.view', self::EVENT_FIELDS);
        } catch (WireError $error) {
            if ($error->httpStatus() !== 403) {
                throw $error;
            }

            return null;
        }
        $this->assertSameAuthority($write, $read);

        return $read;
    }

    private function eventProjection(object $event, ?PreparedAuthorization $grant): object
    {
        $record = array_intersect_key((array) $event, array_flip(self::EVENT_FIELDS));

        return (object) ($grant === null ? [] : $this->fields->projectRead($grant->fields, $record));
    }

    private function assertSameAuthority(PreparedAuthorization $first, PreparedAuthorization $second): void
    {
        if ([$first->connection, $first->accountId, $first->companyId, $first->actorId, $first->principalId,
            $first->activeRoleId, $first->sessionId, $first->assignmentId, $first->roleRevision, $first->policyEpoch,
            $first->sessionEpoch, $first->accessEpoch, $first->orgScopeEpoch, $first->hierarchyEpoch] !==
            [$second->connection, $second->accountId, $second->companyId, $second->actorId, $second->principalId,
                $second->activeRoleId, $second->sessionId, $second->assignmentId, $second->roleRevision, $second->policyEpoch,
                $second->sessionEpoch, $second->accessEpoch, $second->orgScopeEpoch, $second->hierarchyEpoch]) {
            throw CalendarProblems::contention();
        }
    }

    private function schedule(Connection $db, object $event): void
    {
        if ($event->rrule !== null && $event->status !== 'cancelled') {
            $this->wakeups->horizon($db, $event->company_id, $event->id, new DateTimeImmutable());
        }
    }
}
