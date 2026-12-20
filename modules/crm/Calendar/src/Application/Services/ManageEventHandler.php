<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use App\Operations\OperationReceiptStore;
use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\OperationResultEnvelope;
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
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\ManagePersonalReminderRepository;
use FlexCrm\Modules\Sales\Contracts\MeetingActivitySync;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Throwable;

final readonly class ManageEventHandler
{
    private const array EVENT_FIELDS = [
        'id', 'calendar_id', 'title', 'description', 'status', 'visibility', 'transparency', 'timezone',
        'dtstart_local', 'normalized_dtstart_local', 'dtstart_utc', 'duration_seconds', 'all_day_days',
        'utc_offset_minutes', 'rrule', 'dst_adjusted', 'series_root_id', 'split_from_event_id',
        'paired_crm_activity_id', 'buffer_before_minutes', 'buffer_after_minutes',
        'version', 'attendees', 'resource_id', 'subject_ref', 'discussion_status', 'discussion_channel_id',
    ];

    private const array INSTANCE_FIELDS = [
        'id', 'title', 'visibility', 'starts_at', 'ends_at', 'status', 'transparency',
        'all_day_days', 'utc_offset_minutes', 'dst_adjusted',
    ];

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
        private BookResourceHandler $resourceBooking,
        private ManagePersonalReminderRepository $personalReminders,
        private ?OperationReceiptStore $receipts = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private ?Container $container = null,
        private ?Closure $discussionEnsurer = null,
    ) {}

    public function save(?string $id, array $input, ?string $idempotencyKey = null): object
    {
        if (isset($input['duration_seconds']) && isset($input['all_day_days'])) {
            throw CalendarProblems::invalid('duration_seconds and all_day_days are mutually exclusive.');
        }
        if ($id === null && !isset($input['duration_seconds']) && !isset($input['all_day_days'])) {
            throw CalendarProblems::invalid('Either duration_seconds or all_day_days is required.');
        }

        $grant = $this->access->prepare(
            $id === null ? 'cal.event.create' : 'cal.event.edit',
            [...array_keys($input), 'crm_entity.id', 'crm_entity.type'],
            input: $input,
        );
        $read = $this->readForMutation($grant);

        if (isset($input['resource_id']) && $input['resource_id'] !== null) {
            $resourceGrant = $this->prepareResourceBookingGrant($grant);
            $this->assertSameAuthority($grant, $resourceGrant);
        }

        $subjectRef = array_key_exists('subject_ref', $input) ? $input['subject_ref'] : null;
        $subjectSpec = $subjectRef !== null ? $this->parseAndAuthorizeSubjectRef($subjectRef, $grant) : null;

        [$deal, $facts] = $this->dealProof($id, $input['crm_entity']['id'] ?? null, $grant);

        $opName = $id === null ? 'calendar.events.create' : 'calendar.events.update';
        $digestPayload = ['id' => $id, 'input' => $input];
        $postCommitContext = null;

        $projection = $this->access->execute($grant, function (Connection $db) use (
            $id, $input, $deal, $facts, $read, $grant, $idempotencyKey, $opName, $digestPayload, $subjectSpec, &$postCommitContext
        ): object {
            if ($idempotencyKey !== null) {
                $replay = $this->fenceReceipt($db, $opName, $idempotencyKey, $digestPayload, $grant->principalId);
                if ($replay !== null) {
                    if ($id === null && isset($replay['id']) && is_string($replay['id'])) {
                        $postCommitContext = [
                            'account_id' => $grant->accountId,
                            'company_id' => $grant->companyId,
                            'actor_id' => $grant->actorId,
                            'event_id' => $replay['id'],
                            'status' => (string) ($replay['status'] ?? 'confirmed'),
                        ];
                    }

                    return (object) $replay;
                }
            }

            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $actor = $scope->actorId ?? throw CalendarProblems::denied();

            if ($subjectSpec !== null) {
                $this->verifySubjectExistsInCompany($db, $company, $actor, $subjectSpec);
            }

            $event = $id !== null ? $this->events->event($db, $id) : null;
            $calendarId = $input['calendar_id'] ?? $event?->calendar_id ?? throw CalendarProblems::invalid();
            $this->calendars->calendar($db, $scope, $calendarId, CalendarAclResolver::EDIT);
            if ($event !== null) {
                if ($event->calendar_id !== $calendarId) {
                    throw CalendarProblems::invalid('An event cannot change calendars.');
                }
                $event = $this->pairs->lockEvent($db, $event->id);
                $this->calendars->calendar($db, $scope, $event->calendar_id, CalendarAclResolver::EDIT);
                if (isset($input['version']) && (int) ($event->version ?? 1) !== (int) $input['version']) {
                    throw CalendarProblems::fromCode('version_conflict', 409, 'Event version conflict.');
                }
            }

            if (array_key_exists('attendees', $input)) {
                $this->assertInternalCompanyMembers($db, $company, $input['attendees']);
            }

            $mode = $input['scope'] ?? 'all';
            $at = $input['recurrence_id'] ?? null;
            $fields = array_diff_key($input, array_flip([
                'scope', 'recurrence_id', 'crm_entity', 'calendar_id', 'reminders',
                'version', 'attendees', 'resource_id',
            ]));

            if ($mode !== 'all') {
                if ($event === null || $at === null || $deal !== null || isset($input['reminders']) || $calendarId !== $event->calendar_id) {
                    throw CalendarProblems::invalid();
                }
                if (isset($input['resource_id']) && $input['resource_id'] !== null) {
                    throw CalendarProblems::fromCode('cal.resource.recurring_not_supported_v1', 422, 'Recurring resource bookings are unavailable.');
                }
                $occurrenceUtc = new DateTimeImmutable($at);
                $updated = $this->series->execute($db, $event, $mode, $occurrenceUtc, $fields);
                if (array_key_exists('attendees', $input)) {
                    $this->events->syncAttendees($db, $company, $updated->id, $input['attendees']);
                }
                $this->schedule($db, $updated);
                if ($updated->id !== $event->id) {
                    $this->changes->execute($db, $this->events->event($db, $event->id), 'modified');
                    $this->changes->execute($db, $updated, $updated->status === 'cancelled' ? 'deleted' : 'added');
                } else {
                    $this->changes->execute($db, $updated, 'modified');
                }

                $this->recalculatePersonalRemindersForSeries($db, $company, $event, $updated, $mode, $occurrenceUtc, $fields);

                $result = $this->buildEventProjection($db, $company, $updated, $read);
                if ($idempotencyKey !== null) {
                    $this->storeReceipt($db, $opName, $idempotencyKey, $digestPayload, $grant->principalId, 200, (array) $result);
                }

                return $result;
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
            if ($rule !== null && isset($input['resource_id']) && $input['resource_id'] !== null) {
                throw CalendarProblems::fromCode('cal.resource.recurring_not_supported_v1', 422, 'Recurring resource bookings are unavailable.');
            }

            $local = (string) ($fields['dtstart_local'] ?? $event?->dtstart_local ?? throw CalendarProblems::invalid());
            $zone = (string) ($fields['timezone'] ?? $event?->timezone ?? throw CalendarProblems::invalid());
            $utcOffsetInput = array_key_exists('utc_offset_minutes', $fields)
                ? ($fields['utc_offset_minutes'] !== null ? (int) $fields['utc_offset_minutes'] : null)
                : null;
            unset($fields['utc_offset_minutes']);

            $allDayDays = array_key_exists('all_day_days', $fields)
                ? ($fields['all_day_days'] !== null ? (int) $fields['all_day_days'] : null)
                : (array_key_exists('duration_seconds', $fields) && $fields['duration_seconds'] !== null
                    ? null
                    : (isset($event->all_day_days) ? (int) $event->all_day_days : null));

            $normalizedLocal = null;
            if ($allDayDays !== null) {
                $range = $this->recurrence->allDayRange($local, $zone, $allDayDays);
                $startUtc = $range['start_utc'];
                $endUtc = $range['end_utc'];
                $durationSeconds = $range['duration_seconds'];
                $dtstartLocalToStore = $range['local_start'];
                $dstAdjusted = $range['dst_adjusted'];
                $utcOffsetResolved = $range['utc_offset_minutes'];
            } else {
                $start = $this->recurrence->start($local, $zone, $utcOffsetInput);
                $startUtc = $start['utc'];
                $durationSeconds = (int) ($fields['duration_seconds'] ?? $event?->duration_seconds ?? throw CalendarProblems::invalid());
                $endUtc = $startUtc->modify('+'.$durationSeconds.' seconds');
                $dtstartLocalToStore = $start['local'];
                $dstAdjusted = $start['dst_adjusted'];
                $utcOffsetResolved = $start['utc_offset_minutes'];
                if ($dstAdjusted) {
                    $normalizedLocal = $start['normalized_local'];
                }
            }

            $eventId = $id ?? (string) Str::uuid7();
            $saveFields = [
                'calendar_id' => $calendarId,
                'dtstart_local' => $dtstartLocalToStore,
                'timezone' => $zone,
                'dtstart_utc' => $startUtc->format(DATE_ATOM),
                'duration_seconds' => $durationSeconds,
                'all_day_days' => $allDayDays,
                'dst_adjusted' => $dstAdjusted,
                'tzdata_version' => $this->recurrence->tzdataVersion($zone),
            ] + $fields + ($event === null ? ['ical_uid' => $eventId] : []);

            $saved = $this->events->save($db, $company, $eventId, $saveFields);

            if (array_key_exists('attendees', $input)) {
                $this->events->syncAttendees($db, $company, $saved->id, $input['attendees']);
            }

            // Atomic resource booking inside the same Calendar DB transaction (409 rolls back event + attendees).
            $timeChanged = $event !== null && (
                (new DateTimeImmutable($event->dtstart_utc)) != $startUtc
                || (int) $event->duration_seconds !== $durationSeconds
            );
            $hasResourceKey = array_key_exists('resource_id', $input);
            if ($event === null && $hasResourceKey && $input['resource_id'] !== null) {
                $bookingHandler = $this->resourceBooking ?? throw CalendarProblems::invalid('Resource booking service is unavailable.');
                $bookingKey = $this->deriveBookingKey((string) ($idempotencyKey ?? $saved->id), (string) $input['resource_id']);
                $bookingHandler->bookInTransaction($db, $scope, $input['resource_id'], $saved->id, $startUtc, $endUtc, $bookingKey, $rule);
            } elseif ($event !== null && ($hasResourceKey || $timeChanged)) {
                $currentResource = $this->events->activeBookingResourceId($db, $company, $saved->id);
                $targetResource = $hasResourceKey ? $input['resource_id'] : $currentResource;
                if ($hasResourceKey || $currentResource !== null) {
                    $bookingHandler = $this->resourceBooking ?? throw CalendarProblems::invalid('Resource booking service is unavailable.');
                    $bookingKey = $this->deriveBookingKey((string) ($idempotencyKey ?? Str::uuid7()), (string) ($targetResource ?? 'release'));
                    $bookingHandler->replaceBookingInTransaction($db, $scope, $targetResource, $saved->id, $startUtc, $endUtc, $bookingKey, $rule);
                }
            }

            $this->materialize->execute($db, $saved, new DateTimeImmutable(), false);
            $this->schedule($db, $saved);
            $this->changes->execute(
                $db,
                $saved,
                $saved->status === 'cancelled' ? 'deleted' : ($event === null ? 'added' : 'modified'),
                reminderUser: $scope->actorId,
                reminderOffsets: $input['reminders'] ?? null,
            );
            if ($deal !== null) {
                $this->pairs->sync($db, $scope, $saved->id, $deal);
                $saved = $this->events->event($db, $eventId);
            }

            if ($event !== null) {
                if ($saved->status === 'cancelled') {
                    $this->personalReminders->recalculateRelativeForSource(
                        $db,
                        $company,
                        'event',
                        $saved->id,
                        cancelled: true,
                    );
                } else {
                    $oldStartUtc = new DateTimeImmutable((string) $event->dtstart_utc);
                    if ($oldStartUtc != $startUtc) {
                        $deltaSeconds = $startUtc->getTimestamp() - $oldStartUtc->getTimestamp();
                        $this->personalReminders->recalculateRelativeForSource(
                            $db,
                            $company,
                            'event',
                            $saved->id,
                            occurrenceKey: null,
                            newTargetUtc: $startUtc,
                            cancelled: false,
                            deltaSeconds: $deltaSeconds,
                        );
                    }
                }
            }

            $result = $this->buildEventProjection($db, $company, $saved, $read, $utcOffsetResolved, $normalizedLocal);

            if ($idempotencyKey !== null) {
                $this->storeReceipt($db, $opName, $idempotencyKey, $digestPayload, $grant->principalId, $id === null ? 201 : 200, (array) $result);
            }

            if ($id === null && $saved->status !== 'cancelled') {
                $postCommitContext = [
                    'account_id' => $grant->accountId,
                    'company_id' => $company,
                    'actor_id' => $actor,
                    'event_id' => $saved->id,
                    'status' => (string) $saved->status,
                ];
            }

            return $result;
        });

        // S04: Prepare Chatom entity discussion channel strictly AFTER DB commit with deterministic key.
        if ($postCommitContext !== null && $postCommitContext['status'] !== 'cancelled') {
            [$discussionStatus, $channelId] = $this->prepareDiscussionAfterCommit(
                $postCommitContext['account_id'],
                $postCommitContext['company_id'],
                $postCommitContext['actor_id'],
                $postCommitContext['event_id'],
            );
            if ($read !== null) {
                $projection->discussion_status = $discussionStatus;
                $projection->discussion_channel_id = $channelId;
            }
        }

        return $projection;
    }

    public function delete(string $id, array $options = [], ?string $idempotencyKey = null): void
    {
        $scopeMode = (string) ($options['scope'] ?? 'all');
        $recurrenceId = $options['recurrence_id'] ?? null;
        if ($scopeMode !== 'all' && (!is_string($recurrenceId) || $recurrenceId === '')) {
            throw CalendarProblems::invalid('recurrence_id is required when scope is this_only or this_and_following.');
        }
        $expectedVersion = isset($options['version']) ? (int) $options['version'] : null;

        $grant = $this->prepareCancelGrant();
        $digestPayload = [
            'id' => $id,
            'scope' => $scopeMode,
            'recurrence_id' => $recurrenceId,
            'version' => $expectedVersion,
        ];

        $this->access->execute($grant, function (Connection $db) use (
            $id, $scopeMode, $recurrenceId, $expectedVersion, $idempotencyKey, $grant, $digestPayload
        ): void {
            if ($idempotencyKey !== null) {
                $replay = $this->fenceReceipt($db, 'calendar.events.delete', $idempotencyKey, $digestPayload, $grant->principalId);
                if ($replay !== null) {
                    return;
                }
            }

            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $actor = $scope->actorId ?? throw CalendarProblems::denied();

            $event = $this->pairs->lockEvent($db, $id);
            $this->calendars->calendar($db, $scope, $event->calendar_id, CalendarAclResolver::EDIT);

            if ($expectedVersion !== null && (int) ($event->version ?? 1) !== $expectedVersion) {
                throw CalendarProblems::fromCode('version_conflict', 409, 'Event version conflict.');
            }

            if ($scopeMode !== 'all') {
                $occurrenceUtc = new DateTimeImmutable((string) $recurrenceId);
                $updated = $this->series->execute($db, $event, $scopeMode, $occurrenceUtc, ['status' => 'cancelled']);
                $this->schedule($db, $updated);
                if ($updated->id !== $event->id) {
                    $this->changes->execute($db, $this->events->event($db, $event->id), 'modified');
                    $this->changes->execute($db, $updated, 'deleted');
                } else {
                    $this->changes->execute($db, $updated, 'modified');
                }
                $this->personalReminders->recalculateRelativeForSource(
                    $db,
                    $company,
                    'event',
                    $event->id,
                    occurrenceKey: $occurrenceUtc,
                    cancelled: true,
                    includeFromOccurrence: $scopeMode === 'this_and_following',
                );
            } else {
                $saved = $this->events->save($db, $company, $event->id, ['status' => 'cancelled']);
                $this->materialize->execute($db, $saved, new DateTimeImmutable(), false);
                $this->changes->execute($db, $saved, 'deleted');
                $this->personalReminders->recalculateRelativeForSource(
                    $db,
                    $company,
                    'event',
                    $saved->id,
                    cancelled: true,
                );
            }

            if ($idempotencyKey !== null) {
                $this->storeReceipt($db, 'calendar.events.delete', $idempotencyKey, $digestPayload, $grant->principalId, 204, []);
            }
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
                        'all_day_days' => $instance['all_day_days'] ?? null,
                        'utc_offset_minutes' => $instance['utc_offset_minutes'] ?? null,
                        'dst_adjusted' => $instance['dst_adjusted'] ?? false,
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
            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $event = $this->events->event($db, $id);
            $calendar = $this->calendars->calendar($db, $scope, $event->calendar_id, CalendarAclResolver::VIEW);
            if ($calendar->access_rank < CalendarAclResolver::EDIT && in_array($event->visibility, ['private', 'confidential'], true)) {
                unset($event->title, $event->description, $event->paired_crm_activity_id, $event->subject_ref);
            }

            return $this->buildEventProjection($db, $company, $event, $grant);
        });
    }

    public function respond(string $id, string $status, ?int $expectedVersion = null, ?string $idempotencyKey = null): void
    {
        $grant = $this->access->prepare('cal.event.respond', ['partstat', 'version'], input: ['partstat' => $status]);
        $digestPayload = ['id' => $id, 'partstat' => $status, 'version' => $expectedVersion];

        $this->access->execute($grant, function (Connection $db) use (
            $id, $status, $expectedVersion, $idempotencyKey, $grant, $digestPayload
        ): void {
            if ($idempotencyKey !== null) {
                $replay = $this->fenceReceipt($db, 'calendar.events.rsvp', $idempotencyKey, $digestPayload, $grant->principalId);
                if ($replay !== null) {
                    return;
                }
            }

            $scope = $this->database->scope();
            $company = $scope->scopeId ?? throw CalendarProblems::denied();
            $actor = $scope->actorId ?? throw CalendarProblems::denied();

            $event = $this->events->event($db, $id, true);
            if ($event->company_id !== $company) {
                throw CalendarProblems::missing();
            }

            $isInvitee = $this->events->isAttendee($db, $company, $id, $actor);
            if (!$isInvitee) {
                // If caller can see the event in their company but is not an invitee -> 403 (zero writes).
                // If calendar is not visible at all -> 404 (do not reveal existence).
                $this->calendars->calendar($db, $scope, $event->calendar_id, CalendarAclResolver::BUSY);
                throw CalendarProblems::permissionDenied('Only invited attendees may respond to this event.');
            }

            if ($event->status === 'cancelled') {
                throw CalendarProblems::fromCode('version_conflict', 409, 'Cannot respond to a cancelled event.');
            }
            if ($expectedVersion !== null && (int) ($event->version ?? 1) !== $expectedVersion) {
                throw CalendarProblems::fromCode('version_conflict', 409, 'Invitation version has changed.');
            }

            if (!$this->events->respond($db, $company, $id, $actor, $status)) {
                throw CalendarProblems::permissionDenied('Only invited attendees may respond to this event.');
            }

            if ($idempotencyKey !== null) {
                $this->storeReceipt($db, 'calendar.events.rsvp', $idempotencyKey, $digestPayload, $grant->principalId, 204, []);
            }
        });
    }

    /** @return array{0: string, 1: ?string} */
    private function prepareDiscussionAfterCommit(string $accountId, string $companyId, string $actorId, string $eventId): array
    {
        $ensurer = $this->discussionEnsurer;
        if ($ensurer === null && $this->container !== null && $this->container->bound('calendar.discussion_ensurer')) {
            $candidate = $this->container->make('calendar.discussion_ensurer');
            if ($candidate instanceof Closure) {
                $ensurer = $candidate;
            }
        }
        if ($ensurer === null) {
            return ['pending', null];
        }

        $deterministicKey = 'cal:event:discussion:'.$eventId;
        try {
            $channelId = $ensurer($accountId, $companyId, $actorId, $eventId, $deterministicKey);
            if (is_string($channelId) && $channelId !== '') {
                return ['ready', $channelId];
            }

            return ['failed', null];
        } catch (Throwable) {
            return ['failed', null];
        }
    }

    /** @return array{entity: string, id: string, permission: string, grant: PreparedAuthorization} */
    private function parseAndAuthorizeSubjectRef(string $subjectRef, PreparedAuthorization $calendar): array
    {
        $parts = explode(':', $subjectRef, 2);
        if (count($parts) !== 2) {
            throw CalendarProblems::invalid('Invalid subject_ref format.');
        }
        [$entity, $targetId] = $parts;
        $targetId = strtolower($targetId);

        $permission = match ($entity) {
            'tasks.task' => 'tasks.task.view',
            'sales.deal', 'crm.deal' => 'crm.deal.view',
            'projects.project' => 'projects.project.view',
            'calendar.event' => 'cal.event.view',
            'messenger.message' => 'messenger.channel.read',
            default => throw CalendarProblems::invalid('Unsupported subject_ref entity type.'),
        };

        $subjectGrant = $this->access->prepare($permission, ['id'], collection: true);
        $this->assertSameAuthority($calendar, $subjectGrant);

        return ['entity' => $entity, 'id' => $targetId, 'permission' => $permission, 'grant' => $subjectGrant];
    }

    /** @param array{entity: string, id: string, permission: string, grant: PreparedAuthorization} $spec */
    private function verifySubjectExistsInCompany(Connection $db, string $company, string $actor, array $spec): void
    {
        $exists = match ($spec['entity']) {
            'tasks.task' => (bool) $db->scalar(
                sprintf('SELECT EXISTS (SELECT 1 FROM %s WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL)', TaskTable::Tasks->qualified($db)),
                [$company, $spec['id']],
                false,
            ),
            'sales.deal', 'crm.deal' => (bool) $db->scalar(
                sprintf(
                    'SELECT EXISTS (SELECT 1 FROM %s WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL)',
                    (bool) $db->scalar("SELECT pg_catalog.to_regclass('sales.deals') IS NOT NULL", [], false) ? 'sales.deals' : 'crm.crm_deals',
                ),
                [$company, $spec['id']],
                false,
            ),
            'projects.project' => (bool) $db->scalar(
                'SELECT EXISTS (SELECT 1 FROM projects.projects WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL)',
                [$company, $spec['id']],
                false,
            ),
            'calendar.event' => (bool) $db->scalar(
                sprintf(
                    'SELECT EXISTS (SELECT 1 FROM %s WHERE company_id = ?::uuid AND id = ?::uuid AND status <> \'cancelled\')',
                    (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.events') IS NOT NULL", [], false) ? 'calendar.events' : 'office_ops.cal_events',
                ),
                [$company, $spec['id']],
                false,
            ),
            // Messenger messages reside in the separate `messenger` cell; cross-cell DB reads are forbidden (S04).
            // Caller authorization (`messenger.channel.read`) is verified in parseAndAuthorizeSubjectRef().
            'messenger.message' => preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $spec['id']) === 1,
            default => false,
        };

        if (!$exists) {
            throw CalendarProblems::missing('Referenced subject_ref was not found in the active company.');
        }
    }

    /** @param list<string> $attendees */
    private function assertInternalCompanyMembers(Connection $db, string $company, array $attendees): void
    {
        if ($attendees === []) {
            return;
        }
        $unique = array_values(array_unique(array_map(static fn (string $u): string => strtolower(trim($u)), $attendees)));
        $membersTable = (bool) $db->scalar("SELECT pg_catalog.to_regclass('org.company_members') IS NOT NULL", [], false)
            ? 'org.company_members'
            : 'org.org_company_members';
        $placeholders = implode(', ', array_fill(0, count($unique), '?::uuid'));
        $count = (int) $db->scalar(
            "SELECT COUNT(DISTINCT user_id) FROM {$membersTable} WHERE company_id = ?::uuid AND deleted_at IS NULL AND user_id IN ({$placeholders})",
            [$company, ...$unique],
            false,
        );
        if ($count !== count($unique)) {
            throw CalendarProblems::invalid('External or non-company attendees are not supported.');
        }
    }

    private function recalculatePersonalRemindersForSeries(
        Connection $db,
        string $company,
        object $event,
        object $updated,
        string $mode,
        DateTimeImmutable $occurrenceUtc,
        array $fields,
    ): void {
        $isCancelled = ($fields['status'] ?? null) === 'cancelled';
        if ($mode === 'this_only') {
            if ($isCancelled) {
                $this->personalReminders->recalculateRelativeForSource(
                    $db,
                    $company,
                    'event',
                    $event->id,
                    occurrenceKey: $occurrenceUtc,
                    cancelled: true,
                );

                return;
            }
            if (isset($fields['dtstart_local']) || isset($fields['timezone']) || isset($fields['utc_offset_minutes']) || isset($fields['all_day_days'])) {
                $zone = (string) ($fields['timezone'] ?? $event->timezone);
                $local = (string) ($fields['dtstart_local'] ?? $occurrenceUtc->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s'));
                if (isset($fields['all_day_days']) && $fields['all_day_days'] !== null) {
                    $resolvedUtc = $this->recurrence->allDayRange($local, $zone, (int) $fields['all_day_days'])['start_utc'];
                } else {
                    $resolvedUtc = $this->recurrence->start(
                        $local,
                        $zone,
                        isset($fields['utc_offset_minutes']) ? (int) $fields['utc_offset_minutes'] : null,
                    )['utc'];
                }
                $this->personalReminders->recalculateRelativeForSource(
                    $db,
                    $company,
                    'event',
                    $event->id,
                    occurrenceKey: $occurrenceUtc,
                    newTargetUtc: $resolvedUtc,
                    cancelled: false,
                );
            }

            return;
        }

        if ($isCancelled) {
            $this->personalReminders->recalculateRelativeForSource(
                $db,
                $company,
                'event',
                $event->id,
                occurrenceKey: $occurrenceUtc,
                cancelled: true,
                includeFromOccurrence: true,
            );

            return;
        }

        $newFirstOccurrenceUtc = new DateTimeImmutable((string) $updated->dtstart_utc);
        $deltaSeconds = $newFirstOccurrenceUtc->getTimestamp() - $occurrenceUtc->getTimestamp();
        $this->personalReminders->recalculateRelativeForSource(
            $db,
            $company,
            'event',
            $event->id,
            occurrenceKey: $occurrenceUtc,
            newTargetUtc: $newFirstOccurrenceUtc,
            cancelled: false,
            includeFromOccurrence: true,
            deltaSeconds: $deltaSeconds,
            rebindSourceId: (string) $updated->id,
        );
    }

    private function deriveBookingKey(string $base, string $suffix): string
    {
        $key = $base.':res:'.$suffix;

        return strlen($key) <= 128 ? $key : 'cal:res:'.hash('sha256', $key);
    }

    private function prepareResourceBookingGrant(PreparedAuthorization $calendar): PreparedAuthorization
    {
        try {
            return $this->access->prepare('calendar.resource.book', ['resource_id']);
        } catch (DomainProblem|WireError $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if ($status !== 403) {
                throw $error;
            }

            return $this->access->prepare('cal.resource.manage', ['resource_id']);
        }
    }

    private function prepareCancelGrant(): PreparedAuthorization
    {
        try {
            return $this->access->prepare('cal.event.edit', ['status', 'scope', 'recurrence_id', 'version']);
        } catch (DomainProblem|WireError $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if ($status !== 403) {
                throw $error;
            }

            return $this->access->prepare('calendar.event.cancel', ['status', 'scope', 'recurrence_id', 'version']);
        }
    }

    /** @return array<string, mixed>|null */
    private function fenceReceipt(Connection $db, string $operation, string $key, array $payload, string $principalId): ?array
    {
        $digest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue($payload))->value;
        try {
            if ($this->receipts !== null) {
                return $this->receipts->fence($db, $operation, $key, $digest, $principalId)?->payload;
            }
            $row = $db->selectOne(
                "SELECT * FROM integration.fence_operation_v1(?, ?, decode(?, 'hex'), ?::uuid)",
                [$operation, $key, substr($digest, strlen(JcsDigest::PREFIX)), $principalId],
                false,
            );

            return match ($row?->outcome) {
                'fresh' => null,
                'busy' => throw CalendarProblems::fromCode('command_in_progress', 409, 'Retry the calendar operation.'),
                'mismatch' => throw CalendarProblems::fromCode('idempotency_conflict', 409, 'This idempotency key belongs to a different request.'),
                'replay' => json_decode((string) $row->body, true, flags: JSON_THROW_ON_ERROR),
                default => null,
            };
        } catch (DomainProblem $error) {
            throw match ($error->errorCode) {
                'protocol.idempotency_payload_mismatch' => CalendarProblems::fromCode('idempotency_conflict', 409, 'This idempotency key belongs to a different request.'),
                'protocol.command_in_progress' => CalendarProblems::fromCode('command_in_progress', 409, 'Retry the calendar operation.'),
                default => $error,
            };
        }
    }

    /** @param array<string, mixed> $body */
    private function storeReceipt(Connection $db, string $operation, string $key, array $payload, string $principalId, int $status, array $body): void
    {
        $digest = JcsDigest::ofCanonical($this->jcs->canonicalizeValue($payload))->value;
        if ($this->receipts !== null) {
            $this->receipts->store($db, $operation, $key, $digest, $principalId, new OperationResultEnvelope($status, $body));

            return;
        }
        $db->selectOne(
            "SELECT integration.store_operation_v1(?, ?, decode(?, 'hex'), ?::uuid, ?::smallint, ?::jsonb)",
            [
                $operation,
                $key,
                substr($digest, strlen(JcsDigest::PREFIX)),
                $principalId,
                $status,
                json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
            false,
        );
    }

    private function buildEventProjection(
        Connection $db,
        string $company,
        object $event,
        ?PreparedAuthorization $grant,
        ?int $utcOffsetMinutes = null,
        ?string $normalizedLocal = null,
    ): object {
        $record = array_intersect_key((array) $event, array_flip(self::EVENT_FIELDS));
        $record['version'] = (int) ($event->version ?? 1);
        $record['all_day_days'] = isset($event->all_day_days) ? (int) $event->all_day_days : null;
        if ($utcOffsetMinutes !== null) {
            $record['utc_offset_minutes'] = $utcOffsetMinutes;
        } elseif (isset($event->dtstart_utc, $event->timezone)) {
            $record['utc_offset_minutes'] = $this->recurrence->utcOffsetMinutes(
                new DateTimeImmutable((string) $event->dtstart_utc),
                (string) $event->timezone,
            );
        }
        if ($normalizedLocal !== null) {
            $record['normalized_dtstart_local'] = $normalizedLocal;
        }
        $attendees = $this->events->attendees($db, $company, $event->id);
        $record['attendees'] = array_map(static fn (object $row): string => (string) $row->user_id, $attendees);
        $resourceId = $this->events->activeBookingResourceId($db, $company, $event->id);
        if ($resourceId !== null) {
            $record['resource_id'] = $resourceId;
        }

        return (object) ($grant === null ? [] : $this->fields->projectRead($grant->fields, $record));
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
        } catch (WireError|DomainProblem $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if ($status !== 403) {
                throw $error;
            }

            return null;
        }
        $this->assertSameAuthority($write, $read);

        return $read;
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
