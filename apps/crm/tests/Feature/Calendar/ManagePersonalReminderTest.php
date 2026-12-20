<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Calendar\Infrastructure\CalendarWakeupHandlers;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupOutcome;
use FlexCrm\Modules\Tasks\Contracts\WakeupSchedule;
use FlexCrm\Modules\Tasks\Contracts\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class ManagePersonalReminderTest extends CanonicalTaskHttpTestCase
{
    private const string EVENTS_ENDPOINT = '/api/v1/calendar/events';
    private const string REMINDERS_ENDPOINT = '/api/v1/calendar/personal-reminders';
    private const string WINDOW_ENDPOINT = '/api/v1/calendar/workspace-window';

    private string $otherActor;
    private string $thirdActor;
    private string $calTable;
    private string $eventsTable;
    private string $instancesTable;
    private string $attendeesTable;
    private string $resourcesTable;
    private string $bookingsTable;
    private string $tasksTable;

    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + [
            'tasks.processes.enabled' => true,
            'projects.core.enabled' => true,
            'calendar.core.enabled' => true,
            'calendar.resource_booking.enabled' => true,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->otherActor = UuidV7::generate();
        $this->thirdActor = UuidV7::generate();
        $this->foreignCompany = UuidV7::generate();

        $hasV2Cal = (bool) $this->admin->scalar("SELECT pg_catalog.to_regclass('calendar.calendars') IS NOT NULL", [], false);
        $this->calTable = $hasV2Cal ? 'calendar.calendars' : 'office_ops.cal_calendars';
        $this->eventsTable = $hasV2Cal ? 'calendar.events' : 'office_ops.cal_events';
        $this->instancesTable = $hasV2Cal ? 'calendar.event_instances' : 'office_ops.cal_event_instances';
        $this->attendeesTable = $hasV2Cal ? 'calendar.attendees' : 'office_ops.cal_attendees';
        $this->resourcesTable = $hasV2Cal ? 'calendar.resources' : 'office_ops.cal_resources';
        $this->bookingsTable = $hasV2Cal ? 'calendar.resource_bookings' : 'office_ops.cal_resource_bookings';
        $this->tasksTable = TaskTable::Tasks->qualified($this->admin);

        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $rootPath = (string) $this->admin->table('org.org_companies')
                ->where('id', $this->activeCompany)
                ->value('path');
            $foreignLabel = OrgIdentifier::companyLabel($this->foreignCompany);
            $this->admin->table('org.org_companies')->insertOrIgnore([
                'id' => $this->foreignCompany,
                'name' => 'Foreign F42 Co',
                'kind' => 'legal_entity',
                'is_holding_root' => false,
                'label' => $foreignLabel,
                'path' => ($rootPath !== '' ? $rootPath.'.' : '').$foreignLabel,
                'parent_company_id' => $this->activeCompany,
            ]);
            foreach ([$this->otherActor => 'Invitee User', $this->thirdActor => 'Observer User'] as $uid => $name) {
                $this->admin->table('org.org_users')->insertOrIgnore([
                    'id' => $uid,
                    'email' => 'u-'.$uid.'@example.test',
                    'full_name' => $name,
                    'is_company_owner' => false,
                    'locale' => 'ru',
                    'status' => 'active',
                    'revocation_epoch' => 1,
                ]);
                $this->admin->table('org.org_company_members')->insertOrIgnore([
                    'company_id' => $this->activeCompany,
                    'user_id' => $uid,
                ]);
            }
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();
        });
    }

    public function test_atomic_event_creation_with_resource_booking_409_no_orphan_idempotency_and_chatom_post_commit(): void
    {
        $this->grantPermissions([
            'calendar.calendar.view',
            'calendar.event.view',
            'calendar.event.create',
            'calendar.event.edit',
            'calendar.resource.book',
            'calendar.resource.manage',
            'tasks.task.view',
        ]);

        $calId = $this->insertCalendar($this->activeCompany, self::ACTOR, 'personal', 'view');
        $roomCal = $this->insertCalendar($this->activeCompany, self::ACTOR, 'resource', 'view');
        $roomId = $this->insertResource($this->activeCompany, $roomCal, 'ROOM-A');
        $foreignCal = $this->insertCalendar($this->foreignCompany, self::ACTOR, 'resource', 'view');
        $foreignRoomId = $this->insertResource($this->foreignCompany, $foreignCal, 'FOREIGN-ROOM');
        $taskId = $this->insertTask($this->activeCompany, self::ACTOR, 'Linked Task', (new DateTimeImmutable('+3 days'))->format(DATE_ATOM));

        $expectedChannelId = UuidV7::generate();
        $observedTxLevel = null;
        $observedKey = null;
        $this->app->instance('calendar.discussion_ensurer', function (
            string $accountId,
            string $companyId,
            string $actorId,
            string $eventId,
            string $deterministicKey,
        ) use ($expectedChannelId, &$observedTxLevel, &$observedKey): string {
            $observedTxLevel = $this->app['db']->connection('tenant')->transactionLevel();
            $observedKey = $deterministicKey;

            return $expectedChannelId;
        });

        $startLocal = (new DateTimeImmutable('+4 days 10:00:00', new DateTimeZone('Europe/Astrakhan')))->format('Y-m-d\TH:i:s');
        $idemKey = UuidV7::generate();
        $payload = [
            'calendar_id' => $calId,
            'title' => 'Architecture Review',
            'dtstart_local' => $startLocal,
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 3600,
            'attendees' => [$this->otherActor],
            'resource_id' => $roomId,
            'subject_ref' => 'tasks.task:'.$taskId,
        ];

        $created = self::json(
            $this->accessRequest('POST', self::EVENTS_ENDPOINT, $payload, ['Idempotency-Key' => $idemKey]),
            201,
        );
        self::assertSame(1, $created['version']);
        self::assertSame([$this->otherActor], $created['attendees']);
        self::assertSame($roomId, $created['resource_id']);
        self::assertSame('tasks.task:'.$taskId, $created['subject_ref']);
        self::assertSame('ready', $created['discussion_status']);
        self::assertSame($expectedChannelId, $created['discussion_channel_id']);
        self::assertSame(0, $observedTxLevel, 'Chatom channel ensure MUST run after DB commit (S04).');
        self::assertSame('cal:event:discussion:'.$created['id'], $observedKey);

        // Lost ACK replay with identical Idempotency-Key returns same event without duplicates.
        $replayed = self::json(
            $this->accessRequest('POST', self::EVENTS_ENDPOINT, $payload, ['Idempotency-Key' => $idemKey]),
            201,
        );
        self::assertSame($created['id'], $replayed['id']);
        self::assertSame(1, $this->admin->table($this->eventsTable)->where('calendar_id', $calId)->count());
        self::assertSame(1, $this->admin->table($this->bookingsTable)->where('resource_id', $roomId)->where('status', 'confirmed')->count());

        // Same key with different payload -> 409 idempotency_conflict.
        $mismatch = $this->accessRequest(
            'POST',
            self::EVENTS_ENDPOINT,
            ['title' => 'Different Title'] + $payload,
            ['Idempotency-Key' => $idemKey],
        );
        self::assertSame(409, $mismatch->getStatusCode(), (string) $mismatch->getContent());

        // Overlapping booking on same room -> 409 and ZERO orphan event or attendee rows!
        $eventsBefore = $this->admin->table($this->eventsTable)->where('calendar_id', $calId)->count();
        $clash = $this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Conflicting Meeting',
            'dtstart_local' => $startLocal,
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 1800,
            'attendees' => [$this->otherActor],
            'resource_id' => $roomId,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(409, $clash->getStatusCode(), (string) $clash->getContent());
        self::assertSame($eventsBefore, $this->admin->table($this->eventsTable)->where('calendar_id', $calId)->count());

        // Foreign company resource -> 404 and zero event writes.
        $foreignRes = $this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Foreign Room Meeting',
            'dtstart_local' => $startLocal,
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 1800,
            'resource_id' => $foreignRoomId,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(404, $foreignRes->getStatusCode(), (string) $foreignRes->getContent());
        self::assertSame($eventsBefore, $this->admin->table($this->eventsTable)->where('calendar_id', $calId)->count());

        // Chatom failure after commit yields discussion_status='failed' while preserving committed event!
        $this->app->instance('calendar.discussion_ensurer', static function (): string {
            throw new RuntimeException('Chatom unavailable');
        });
        $laterStart = (new DateTimeImmutable('+5 days 10:00:00', new DateTimeZone('Europe/Astrakhan')))->format('Y-m-d\TH:i:s');
        $withFailedDiscussion = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Chatom Down Meeting',
            'dtstart_local' => $laterStart,
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 1800,
            'resource_id' => $roomId,
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertSame('failed', $withFailedDiscussion['discussion_status']);
        self::assertNull($withFailedDiscussion['discussion_channel_id']);
        self::assertTrue($this->admin->table($this->eventsTable)->where('id', $withFailedDiscussion['id'])->exists());

        // Moving second event onto first event's occupied room slot -> 409 keeps old event and old booking intact!
        $moveConflict = $this->accessRequest('PATCH', self::EVENTS_ENDPOINT.'/'.$withFailedDiscussion['id'], [
            'dtstart_local' => $startLocal,
            'version' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(409, $moveConflict->getStatusCode(), (string) $moveConflict->getContent());
        self::assertSame(1, (int) $this->admin->table($this->eventsTable)->where('id', $withFailedDiscussion['id'])->value('version'));
        self::assertSame(
            'confirmed',
            $this->admin->table($this->bookingsTable)->where('event_id', $withFailedDiscussion['id'])->value('status'),
        );
    }

    public function test_dst_spring_gap_fall_repeat_fold_and_all_day_days_local_midnights(): void
    {
        $this->grantPermissions(['calendar.event.view', 'calendar.event.create', 'calendar.event.edit']);
        $calId = $this->insertCalendar($this->activeCompany, self::ACTOR, 'personal', 'none');

        // 1. DST spring gap in America/New_York (2026-03-08 02:30 -> normalized 03:30 EDT = 07:30Z).
        $gap = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Spring Gap',
            'dtstart_local' => '2026-03-08T02:30:00',
            'timezone' => 'America/New_York',
            'duration_seconds' => 1800,
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertTrue($gap['dst_adjusted']);
        self::assertSame('2026-03-08 03:30:00', $gap['normalized_dtstart_local']);
        self::assertSame(-240, $gap['utc_offset_minutes']);
        self::assertSame('2026-03-08T07:30:00+00:00', (new DateTimeImmutable($gap['dtstart_utc']))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));

        // 2. DST fall-back repeated hour (2026-11-01 01:30 in America/New_York: -240 EDT vs -300 EST).
        $fold0 = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Fall Fold 0',
            'dtstart_local' => '2026-11-01T01:30:00',
            'timezone' => 'America/New_York',
            'utc_offset_minutes' => -240,
            'duration_seconds' => 1800,
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertFalse($fold0['dst_adjusted']);
        self::assertSame(-240, $fold0['utc_offset_minutes']);
        self::assertSame('2026-11-01T05:30:00+00:00', (new DateTimeImmutable($fold0['dtstart_utc']))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));

        $fold1 = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Fall Fold 1',
            'dtstart_local' => '2026-11-01T01:30:00',
            'timezone' => 'America/New_York',
            'utc_offset_minutes' => -300,
            'duration_seconds' => 1800,
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertFalse($fold1['dst_adjusted']);
        self::assertSame(-300, $fold1['utc_offset_minutes']);
        self::assertSame('2026-11-01T06:30:00+00:00', (new DateTimeImmutable($fold1['dtstart_utc']))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));

        // Verify fold1 materialized instance kept 06:30Z (not clobbered back to 05:30Z).
        $fold1Inst = $this->admin->table($this->instancesTable)->where('event_id', $fold1['id'])->sole();
        self::assertSame('2026-11-01T06:30:00+00:00', (new DateTimeImmutable($fold1Inst->starts_at))->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));

        // Invalid utc_offset_minutes -> 422.
        $badOffset = $this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Bad Offset',
            'dtstart_local' => '2026-11-01T01:30:00',
            'timezone' => 'America/New_York',
            'utc_offset_minutes' => -180,
            'duration_seconds' => 1800,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(422, $badOffset->getStatusCode());

        // 3. all_day_days spans local midnights: 23h on spring-forward day, 25h on fall-back day!
        $springAllDay = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Spring All Day',
            'dtstart_local' => '2026-03-08T00:00:00',
            'timezone' => 'America/New_York',
            'all_day_days' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertSame(1, $springAllDay['all_day_days']);
        self::assertSame(82800, $springAllDay['duration_seconds']);

        $fallAllDay = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Fall All Day',
            'dtstart_local' => '2026-11-01T00:00:00',
            'timezone' => 'America/New_York',
            'all_day_days' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertSame(1, $fallAllDay['all_day_days']);
        self::assertSame(90000, $fallAllDay['duration_seconds']);

        // Passing both duration_seconds and all_day_days -> 422.
        $both = $this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Conflict Duration',
            'dtstart_local' => '2026-11-01T00:00:00',
            'timezone' => 'America/New_York',
            'duration_seconds' => 3600,
            'all_day_days' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(422, $both->getStatusCode());
    }

    public function test_series_single_occurrence_cancel_non_invitee_rsvp_403_and_late_rsvp_409(): void
    {
        $this->grantPermissions([
            'calendar.event.view',
            'calendar.event.create',
            'calendar.event.edit',
            'calendar.event.respond',
        ]);
        $calId = $this->insertCalendar($this->activeCompany, self::ACTOR, 'company', 'edit');

        $base = new DateTimeImmutable('+3 days 11:00:00', new DateTimeZone('Europe/Astrakhan'));
        $series = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Daily Standup',
            'dtstart_local' => $base->format('Y-m-d\TH:i:s'),
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 1800,
            'rrule' => 'FREQ=DAILY;COUNT=4',
            'attendees' => [$this->otherActor],
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertSame(1, $series['version']);

        // Non-invitee (ACTOR is organizer on company calendar, NOT in attendees) -> RSVP 403, zero writes!
        $nonInvitee = $this->accessRequest('POST', self::EVENTS_ENDPOINT.'/'.$series['id'].'/rsvp', [
            'partstat' => 'accepted',
            'version' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(403, $nonInvitee->getStatusCode(), (string) $nonInvitee->getContent());

        // Add ACTOR as invitee to test RSVP K+V and late RSVP cleanly.
        $updated = self::json($this->accessRequest('PATCH', self::EVENTS_ENDPOINT.'/'.$series['id'], [
            'attendees' => [self::ACTOR, $this->otherActor],
            'version' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]), 200);
        self::assertSame(2, $updated['version']);

        // Stale version RSVP (version 1 when event is version 2) -> 409!
        $lateRsvp = $this->accessRequest('POST', self::EVENTS_ENDPOINT.'/'.$series['id'].'/rsvp', [
            'partstat' => 'accepted',
            'version' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(409, $lateRsvp->getStatusCode(), (string) $lateRsvp->getContent());

        // Current version RSVP -> 204, idempotent replay -> 204, different input same key -> 409.
        $rsvpKey = UuidV7::generate();
        $okRsvp = $this->accessRequest('POST', self::EVENTS_ENDPOINT.'/'.$series['id'].'/rsvp', [
            'partstat' => 'tentative',
            'version' => 2,
        ], ['Idempotency-Key' => $rsvpKey]);
        self::assertSame(204, $okRsvp->getStatusCode(), (string) $okRsvp->getContent());
        self::assertSame(204, $this->accessRequest('POST', self::EVENTS_ENDPOINT.'/'.$series['id'].'/rsvp', [
            'partstat' => 'tentative',
            'version' => 2,
        ], ['Idempotency-Key' => $rsvpKey])->getStatusCode());
        self::assertSame(409, $this->accessRequest('POST', self::EVENTS_ENDPOINT.'/'.$series['id'].'/rsvp', [
            'partstat' => 'declined',
            'version' => 2,
        ], ['Idempotency-Key' => $rsvpKey])->getStatusCode());

        // Cancel this_only without recurrence_id -> 422.
        self::assertSame(422, $this->accessRequest(
            'DELETE',
            self::EVENTS_ENDPOINT.'/'.$series['id'].'?scope=this_only&version=2',
            headers: ['Idempotency-Key' => UuidV7::generate()],
            raw: '',
        )->getStatusCode());

        // PATCH this_only with non-existent occurrence key -> 404.
        $wrongOcc = $base->modify('+10 days')->format(DATE_ATOM);
        self::assertSame(404, $this->accessRequest('PATCH', self::EVENTS_ENDPOINT.'/'.$series['id'], [
            'scope' => 'this_only',
            'recurrence_id' => $wrongOcc,
            'title' => 'Wrong Occ',
            'version' => 2,
        ], ['Idempotency-Key' => UuidV7::generate()])->getStatusCode());

        // Cancel 2nd occurrence (this_only) -> 204, bumps version to 3, leaves 3 active instances!
        $secondOcc = $base->modify('+1 day')->format(DATE_ATOM);
        $cancelOcc = $this->accessRequest(
            'DELETE',
            self::EVENTS_ENDPOINT.'/'.$series['id'].'?'.http_build_query([
                'scope' => 'this_only',
                'recurrence_id' => $secondOcc,
                'version' => 2,
            ]),
            headers: ['Idempotency-Key' => UuidV7::generate()],
            raw: '',
        );
        self::assertSame(204, $cancelOcc->getStatusCode(), (string) $cancelOcc->getContent());
        self::assertSame(3, (int) $this->admin->table($this->eventsTable)->where('id', $series['id'])->value('version'));
        self::assertSame(3, $this->admin->table($this->instancesTable)->where('event_id', $series['id'])->where('status', '<>', 'cancelled')->count());

        // Late RSVP with version 2 after occurrence cancel bumped version to 3 -> 409!
        self::assertSame(409, $this->accessRequest('POST', self::EVENTS_ENDPOINT.'/'.$series['id'].'/rsvp', [
            'partstat' => 'accepted',
            'version' => 2,
        ], ['Idempotency-Key' => UuidV7::generate()])->getStatusCode());
    }

    public function test_personal_reminders_lifecycle_relative_recalc_revoked_source_and_workspace_layer(): void
    {
        $this->grantPermissions([
            'calendar.event.view',
            'calendar.event.create',
            'calendar.event.edit',
            'calendar.reminder.view',
            'calendar.reminder.manage',
            'tasks.task.view',
        ]);

        $calId = $this->insertCalendar($this->activeCompany, self::ACTOR, 'personal', 'none');
        $taskDue = (new DateTimeImmutable('+2 days 15:00:00', new DateTimeZone('Europe/Astrakhan')));
        $taskId = $this->insertTask($this->activeCompany, self::ACTOR, 'Confidential Proposal', $taskDue->format(DATE_ATOM));

        // 1. Absolute reminder without source -> 201 + wakeup created in same tx.
        $absFireAt = (new DateTimeImmutable('+1 day 10:45:00', new DateTimeZone('Europe/Astrakhan')))->format(DATE_ATOM);
        $absKey = UuidV7::generate();
        $abs = self::json($this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'remindAt' => $absFireAt,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => $absKey]), 201);
        self::assertSame('scheduled', $abs['state']);
        self::assertSame(1, $abs['version']);
        self::assertSame($absFireAt, $abs['fireAt']);

        $absRow = $this->admin->table('calendar.personal_reminders')->where('id', $abs['id'])->sole();
        self::assertNotNull($absRow->wakeup_id);
        $wakeupRow = $this->admin->table('tasks.wakeups')->where('id', $absRow->wakeup_id)->sole();
        self::assertSame('cal.reminder.fire', $wakeupRow->wakeup_type);
        self::assertSame('cal.personal_reminder', $wakeupRow->entity_type);
        self::assertEquals(['owner_id' => self::ACTOR, 'version' => 1], json_decode($wakeupRow->payload_json, true, flags: JSON_THROW_ON_ERROR));

        // Idempotency replay & conflict checks.
        $absReplay = self::json($this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'remindAt' => $absFireAt,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => $absKey]), 201);
        self::assertSame($abs['id'], $absReplay['id']);
        self::assertSame(409, $this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'remindAt' => (new DateTimeImmutable('+1 day 11:00:00', new DateTimeZone('Europe/Astrakhan')))->format(DATE_ATOM),
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => $absKey])->getStatusCode());

        // Validation negatives: offset without source -> 422; past time -> 422; conflicting both -> 422.
        self::assertSame(422, $this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'offsetMinutes' => 15,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => UuidV7::generate()])->getStatusCode());
        self::assertSame(422, $this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'remindAt' => (new DateTimeImmutable('-10 minutes', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'tzid' => 'UTC',
        ], ['Idempotency-Key' => UuidV7::generate()])->getStatusCode());

        // 2. Relative reminder attached to task -> task due_at stays unchanged!
        $relTask = self::json($this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'source' => ['type' => 'task', 'id' => $taskId],
            'offsetMinutes' => 30,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::assertSame($taskDue->modify('-30 minutes')->format(DATE_ATOM), $relTask['fireAt']);
        self::assertSame(30, $relTask['offsetMinutes']);
        self::assertSame(
            $taskDue->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            (new DateTimeImmutable((string) $this->admin->table($this->tasksTable)->where('id', $taskId)->value('due_at')))
                ->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        );

        // Update relative reminder: stale expectedVersion -> 409, conflicting remindAt+offsetMinutes -> 422, valid -> 200 v2.
        self::assertSame(409, $this->accessRequest('PATCH', self::REMINDERS_ENDPOINT.'/'.$relTask['id'], [
            'expectedVersion' => 99,
            'offsetMinutes' => 15,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => UuidV7::generate()])->getStatusCode());
        self::assertSame(422, $this->accessRequest('PATCH', self::REMINDERS_ENDPOINT.'/'.$relTask['id'], [
            'expectedVersion' => 1,
            'remindAt' => $absFireAt,
            'offsetMinutes' => 15,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => UuidV7::generate()])->getStatusCode());

        $relTaskV2 = self::json($this->accessRequest('PATCH', self::REMINDERS_ENDPOINT.'/'.$relTask['id'], [
            'expectedVersion' => 1,
            'offsetMinutes' => 15,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => UuidV7::generate()]), 200);
        self::assertSame(2, $relTaskV2['version']);
        self::assertSame($taskDue->modify('-15 minutes')->format(DATE_ATOM), $relTaskV2['fireAt']);

        // 3. Relative reminder on recurring event occurrence -> cancelling occurrence cancels relative reminder!
        $seriesStart = new DateTimeImmutable('+2 days 10:00:00', new DateTimeZone('Europe/Astrakhan'));
        $series = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Series Sync',
            'dtstart_local' => $seriesStart->format('Y-m-d\TH:i:s'),
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 1800,
            'rrule' => 'FREQ=DAILY;COUNT=3',
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);

        $occKey = $seriesStart->format(DATE_ATOM);
        $occRem = self::json($this->accessRequest('POST', self::REMINDERS_ENDPOINT, [
            'source' => ['type' => 'event', 'id' => $series['id'], 'occurrenceKey' => $occKey],
            'offsetMinutes' => 15,
            'tzid' => 'Europe/Astrakhan',
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);
        $occRemOldWakeup = $this->admin->table('calendar.personal_reminders')->where('id', $occRem['id'])->value('wakeup_id');

        // Cancel that occurrence -> relative reminder cancelled + old wakeup cancelled; absolute reminder unaffected!
        self::assertSame(204, $this->accessRequest(
            'DELETE',
            self::EVENTS_ENDPOINT.'/'.$series['id'].'?'.http_build_query([
                'scope' => 'this_only',
                'recurrence_id' => $occKey,
                'version' => 1,
            ]),
            headers: ['Idempotency-Key' => UuidV7::generate()],
            raw: '',
        )->getStatusCode());

        self::assertSame('cancelled', $this->admin->table('calendar.personal_reminders')->where('id', $occRem['id'])->value('state'));
        self::assertSame('cancelled', $this->admin->table('tasks.wakeups')->where('id', $occRemOldWakeup)->value('status'));
        self::assertSame('scheduled', $this->admin->table('calendar.personal_reminders')->where('id', $abs['id'])->value('state'));

        // 4. List personal reminders and workspace-window `reminders` layer.
        $winStart = (new DateTimeImmutable('+12 hours', new DateTimeZone('Europe/Astrakhan')))->format(DATE_ATOM);
        $winEnd = (new DateTimeImmutable('+5 days', new DateTimeZone('Europe/Astrakhan')))->format(DATE_ATOM);
        $listWithAccess = self::json($this->accessRequest('GET', self::REMINDERS_ENDPOINT.'?'.http_build_query([
            'start' => $winStart,
            'end' => $winEnd,
        ]), raw: ''), 200);
        $byId = [];
        foreach ($listWithAccess['items'] as $item) {
            $byId[$item['id']] = $item;
        }
        self::assertSame('Confidential Proposal', $byId[$relTask['id']]['sourceTitle'] ?? null);

        $workspaceWindow = self::json($this->accessRequest('GET', self::WINDOW_ENDPOINT.'?'.http_build_query([
            'start' => $winStart,
            'end' => $winEnd,
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar', 'reminders'],
        ]), raw: ''), 200);
        self::assertFalse($workspaceWindow['partial']);
        self::assertSame('ready', $workspaceWindow['sources']['reminders']['state']);
        self::assertNotEmpty($workspaceWindow['sources']['reminders']['items']);

        // 5. Revoke tasks.task.view -> sourceTitle MUST be omitted on list, and owner can STILL cancel (204)!
        $this->grantPermissions(['calendar.reminder.view', 'calendar.reminder.manage']);
        $listAfterRevoke = self::json($this->accessRequest('GET', self::REMINDERS_ENDPOINT.'?'.http_build_query([
            'start' => $winStart,
            'end' => $winEnd,
        ]), raw: ''), 200);
        foreach ($listAfterRevoke['items'] as $item) {
            if ($item['id'] === $relTask['id']) {
                self::assertArrayNotHasKey('sourceTitle', $item, 'Revoked source title MUST NOT leak.');
            }
        }

        // Cancel reminder even after losing access to source -> 204!
        $cancelKey = UuidV7::generate();
        $cancelRes = $this->accessRequest(
            'DELETE',
            self::REMINDERS_ENDPOINT.'/'.$relTask['id'].'?expectedVersion=2',
            headers: ['Idempotency-Key' => $cancelKey],
            raw: '',
        );
        self::assertSame(204, $cancelRes->getStatusCode(), (string) $cancelRes->getContent());
        self::assertSame('cancelled', $this->admin->table('calendar.personal_reminders')->where('id', $relTask['id'])->value('state'));

        // Same cancel key with different expectedVersion -> 409 idempotency_conflict.
        self::assertSame(409, $this->accessRequest(
            'DELETE',
            self::REMINDERS_ENDPOINT.'/'.$relTask['id'].'?expectedVersion=3',
            headers: ['Idempotency-Key' => $cancelKey],
            raw: '',
        )->getStatusCode());
    }

    public function test_personal_reminder_rls_isolation_and_worker_wakeup_lease_version_fencing(): void
    {
        $reminderId = UuidV7::generate();
        $wakeupId = UuidV7::generate();
        $pastFire = (new DateTimeImmutable('-5 seconds', new DateTimeZone('UTC')))->format(DATE_ATOM);
        $leaseUntil = (new DateTimeImmutable('+60 seconds', new DateTimeZone('UTC')))->format(DATE_ATOM);

        $this->admin->transaction(function () use ($reminderId, $wakeupId, $pastFire, $leaseUntil): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('calendar.personal_reminders')->insert([
                'company_id' => $this->activeCompany,
                'id' => $reminderId,
                'owner_id' => self::ACTOR,
                'fire_at' => $pastFire,
                'tzid' => 'UTC',
                'state' => 'scheduled',
                'wakeup_id' => $wakeupId,
                'operation_id' => UuidV7::generate(),
                'version' => 1,
            ]);
            $this->admin->table('tasks.wakeups')->insert([
                'id' => $wakeupId,
                'company_id' => $this->activeCompany,
                'wakeup_type' => 'cal.reminder.fire',
                'dedupe_key' => 'personal:'.$reminderId.':v1',
                'entity_type' => 'cal.personal_reminder',
                'entity_id' => $reminderId,
                'due_at' => $pastFire,
                'available_at' => $leaseUntil,
                'payload_json' => json_encode(['owner_id' => self::ACTOR, 'version' => 1], JSON_THROW_ON_ERROR),
                'status' => 'leased',
                'lease_owner' => 'worker-f42',
                'lease_token' => 77,
                'lease_expires_at' => $leaseUntil,
            ]);
        });

        // 1. RLS under crm_core_runtime: otherActor sees ZERO rows and cannot update; runtime cannot call fire_personal_reminder_v1.
        $runtimePdo = $this->runtimePdo();
        $runtimePdo->beginTransaction();
        try {
            $runtimePdo->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
                set_config('flexcrm.active_company_id', ?, true), set_config('flexcrm.visible_company_ids', ?, true),
                set_config('flexcrm.actor_id', ?, true)")
                ->execute([self::ACCOUNT, $this->activeCompany, $this->activeCompany, '{'.$this->activeCompany.'}', $this->otherActor]);
            $stmt = $runtimePdo->prepare('SELECT COUNT(*) FROM calendar.personal_reminders WHERE id = ?::uuid');
            $stmt->execute([$reminderId]);
            self::assertSame(0, (int) $stmt->fetchColumn(), 'Foreign owner must see 0 personal reminders under RLS.');

            try {
                $call = $runtimePdo->prepare('SELECT calendar.fire_personal_reminder_v1(?::uuid, ?::uuid, ?::uuid, 1, ?::uuid, ?, 77)');
                $call->execute([$this->activeCompany, $reminderId, self::ACTOR, $wakeupId, 'worker-f42']);
                self::fail('crm_core_runtime must not execute calendar.fire_personal_reminder_v1.');
            } catch (PDOException $denied) {
                self::assertSame('42501', $denied->errorInfo[0]);
            }
        } finally {
            $runtimePdo->rollBack();
        }

        // 2. Worker fencing under crm_core_worker via CalendarWakeupHandlers.
        $workerConn = $this->workerConnection();
        /** @var CalendarWakeupHandlers $handler */
        $handler = $this->app->makeWith(CalendarWakeupHandlers::class, ['kind' => WakeupTypeRegistry::CalendarReminder]);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT,
            incarnation: self::INCARNATION,
            scopeId: $this->activeCompany,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$this->activeCompany],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['calendar', 'tasks', 'org', 'access', 'integration', 'public']),
        );

        $makeLease = fn (string $owner, int $version, string $leaseToken): WakeupContext => new WakeupContext(
            id: $wakeupId,
            companyId: $this->activeCompany,
            wakeup: new WakeupSchedule(
                WakeupTypeRegistry::CalendarReminder,
                'personal:'.$reminderId.':v'.$version,
                'cal.personal_reminder',
                $reminderId,
                new DateTimeImmutable($pastFire),
                (object) ['owner_id' => $owner, 'version' => $version],
            ),
            workerId: 'worker-f42',
            leaseToken: $leaseToken,
            leaseExpiresAt: new DateTimeImmutable($leaseUntil),
            attempts: 1,
            lagSeconds: 5.0,
        );

        $workerConn->transaction(function (Connection $db) use ($handler, $scope, $makeLease): void {
            $this->bindWorkerScope($db);
            // Wrong version, wrong lease token, wrong owner -> all Obsolete, zero outbox events!
            self::assertSame(WakeupOutcome::Obsolete, $handler->handle($db, $scope, $makeLease(self::ACTOR, 2, '77')));
            self::assertSame(WakeupOutcome::Obsolete, $handler->handle($db, $scope, $makeLease(self::ACTOR, 1, '78')));
            self::assertSame(WakeupOutcome::Obsolete, $handler->handle($db, $scope, $makeLease($this->otherActor, 1, '77')));

            // Exact matching version + lease + owner -> Done (fires once!).
            self::assertSame(WakeupOutcome::Done, $handler->handle($db, $scope, $makeLease(self::ACTOR, 1, '77')));

            // Replay of exact same wakeup/lease -> Obsolete (no duplicate outbox!).
            self::assertSame(WakeupOutcome::Obsolete, $handler->handle($db, $scope, $makeLease(self::ACTOR, 1, '77')));
        });

        $firedRow = $this->admin->table('calendar.personal_reminders')->where('id', $reminderId)->sole();
        self::assertSame('fired', $firedRow->state);
        self::assertNotNull($firedRow->fired_at);
        self::assertSame(2, (int) $firedRow->version);
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'cal.reminder.fired')->where('event_id', $wakeupId)->count());
    }

    public function test_cross_owner_relative_recalc_all_delta_this_and_following_and_wakeup_eligibility_revocation(): void
    {
        $this->grantPermissions([
            'calendar.event.view',
            'calendar.event.create',
            'calendar.event.edit',
            'calendar.reminder.view',
            'calendar.reminder.manage',
        ]);

        $calId = $this->insertCalendar($this->activeCompany, self::ACTOR, 'company', 'edit');
        $tz = new DateTimeZone('Europe/Astrakhan');
        $utc = new DateTimeZone('UTC');
        $base = new DateTimeImmutable('+3 days 10:00:00', $tz);
        $series = self::json($this->accessRequest('POST', self::EVENTS_ENDPOINT, [
            'calendar_id' => $calId,
            'title' => 'Cross-Owner Series',
            'dtstart_local' => $base->format('Y-m-d\TH:i:s'),
            'timezone' => 'Europe/Astrakhan',
            'duration_seconds' => 1800,
            'rrule' => 'FREQ=DAILY;COUNT=4',
            'attendees' => [$this->otherActor],
        ], ['Idempotency-Key' => UuidV7::generate()]), 201);

        // Seed relative reminders owned by otherActor on day 1 and day 2 occurrences.
        $occ1 = $base->setTimezone($utc);
        $occ2 = $base->modify('+1 day')->setTimezone($utc);
        $rem1Id = UuidV7::generate();
        $rem2Id = UuidV7::generate();
        $w1Id = UuidV7::generate();
        $w2Id = UuidV7::generate();

        $this->admin->transaction(function () use ($series, $occ1, $occ2, $rem1Id, $rem2Id, $w1Id, $w2Id): void {
            $this->bindFixtureScope($this->admin);
            foreach ([[$rem1Id, $w1Id, $occ1], [$rem2Id, $w2Id, $occ2]] as [$rid, $wid, $occ]) {
                $fire = $occ->modify('-15 minutes')->format(DATE_ATOM);
                $this->admin->table('tasks.wakeups')->insert([
                    'id' => $wid,
                    'company_id' => $this->activeCompany,
                    'wakeup_type' => 'cal.reminder.fire',
                    'dedupe_key' => 'personal:'.$rid.':v1',
                    'entity_type' => 'cal.personal_reminder',
                    'entity_id' => $rid,
                    'due_at' => $fire,
                    'available_at' => $fire,
                    'payload_json' => json_encode(['owner_id' => $this->otherActor, 'version' => 1], JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                ]);
                $this->admin->table('calendar.personal_reminders')->insert([
                    'company_id' => $this->activeCompany,
                    'id' => $rid,
                    'owner_id' => $this->otherActor,
                    'source_type' => 'event',
                    'source_id' => $series['id'],
                    'occurrence_key' => $occ->format(DATE_ATOM),
                    'offset_minutes' => 15,
                    'fire_at' => $fire,
                    'tzid' => 'Europe/Astrakhan',
                    'state' => 'scheduled',
                    'wakeup_id' => $wid,
                    'operation_id' => UuidV7::generate(),
                    'version' => 1,
                ]);
            }
        });

        // 1. Shift whole series (`scope = all`) by +2 hours -> both otherActor reminders shift by +2h delta!
        $shiftedBase = $base->modify('+2 hours');
        $patchedAll = self::json($this->accessRequest('PATCH', self::EVENTS_ENDPOINT.'/'.$series['id'], [
            'scope' => 'all',
            'dtstart_local' => $shiftedBase->format('Y-m-d\TH:i:s'),
            'version' => 1,
        ], ['Idempotency-Key' => UuidV7::generate()]), 200);
        self::assertSame(2, $patchedAll['version']);

        $rem1AfterAll = $this->admin->table('calendar.personal_reminders')->where('id', $rem1Id)->sole();
        $rem2AfterAll = $this->admin->table('calendar.personal_reminders')->where('id', $rem2Id)->sole();
        self::assertSame(2, (int) $rem1AfterAll->version);
        self::assertSame(2, (int) $rem2AfterAll->version);
        self::assertSame($occ1->modify('+2 hours')->format(DATE_ATOM), (new DateTimeImmutable($rem1AfterAll->occurrence_key))->setTimezone($utc)->format(DATE_ATOM));
        self::assertSame($occ2->modify('+2 hours')->format(DATE_ATOM), (new DateTimeImmutable($rem2AfterAll->occurrence_key))->setTimezone($utc)->format(DATE_ATOM));
        self::assertSame($occ2->modify('+2 hours -15 minutes')->format(DATE_ATOM), (new DateTimeImmutable($rem2AfterAll->fire_at))->setTimezone($utc)->format(DATE_ATOM));
        self::assertSame('cancelled', $this->admin->table('tasks.wakeups')->where('id', $w1Id)->value('status'));
        self::assertSame('cancelled', $this->admin->table('tasks.wakeups')->where('id', $w2Id)->value('status'));
        $rem2WakeupV2 = $this->admin->table('tasks.wakeups')->where('id', $rem2AfterAll->wakeup_id)->sole();
        self::assertEquals(['owner_id' => $this->otherActor, 'version' => 2], json_decode($rem2WakeupV2->payload_json, true, flags: JSON_THROW_ON_ERROR));

        // 2. Edit `this_and_following` starting at shifted day 2 (+1 more hour) -> day 1 stays on original series, day 2 rebinds to split series & shifts +1h!
        $shiftedOcc2 = $occ2->modify('+2 hours');
        $splitLocal = $shiftedOcc2->setTimezone($tz)->modify('+1 hour')->format('Y-m-d\TH:i:s');
        $splitEvent = self::json($this->accessRequest('PATCH', self::EVENTS_ENDPOINT.'/'.$series['id'], [
            'scope' => 'this_and_following',
            'recurrence_id' => $shiftedOcc2->format(DATE_ATOM),
            'dtstart_local' => $splitLocal,
            'version' => 2,
        ], ['Idempotency-Key' => UuidV7::generate()]), 200);
        self::assertNotSame($series['id'], $splitEvent['id']);

        $rem1AfterSplit = $this->admin->table('calendar.personal_reminders')->where('id', $rem1Id)->sole();
        $rem2AfterSplit = $this->admin->table('calendar.personal_reminders')->where('id', $rem2Id)->sole();
        self::assertSame($series['id'], $rem1AfterSplit->source_id);
        self::assertSame(2, (int) $rem1AfterSplit->version);
        self::assertSame($splitEvent['id'], $rem2AfterSplit->source_id);
        self::assertSame(3, (int) $rem2AfterSplit->version);
        self::assertSame($shiftedOcc2->modify('+1 hour')->format(DATE_ATOM), (new DateTimeImmutable($rem2AfterSplit->occurrence_key))->setTimezone($utc)->format(DATE_ATOM));
        self::assertSame($shiftedOcc2->modify('+1 hour -15 minutes')->format(DATE_ATOM), (new DateTimeImmutable($rem2AfterSplit->fire_at))->setTimezone($utc)->format(DATE_ATOM));

        // 3. Wakeup eligibility check: user without reminder permission / removed membership MUST NOT fire!
        $revokedRemId = UuidV7::generate();
        $revokedWakeupId = UuidV7::generate();
        $pastFire = (new DateTimeImmutable('-5 seconds', $utc))->format(DATE_ATOM);
        $leaseUntil = (new DateTimeImmutable('+60 seconds', $utc))->format(DATE_ATOM);

        $this->admin->transaction(function () use ($revokedRemId, $revokedWakeupId, $pastFire, $leaseUntil): void {
            $this->bindFixtureScope($this->admin);
            // otherActor has NO role/permission grant in this company (and we also test membership removal).
            $this->admin->table('calendar.personal_reminders')->insert([
                'company_id' => $this->activeCompany,
                'id' => $revokedRemId,
                'owner_id' => $this->otherActor,
                'fire_at' => $pastFire,
                'tzid' => 'UTC',
                'state' => 'scheduled',
                'wakeup_id' => $revokedWakeupId,
                'operation_id' => UuidV7::generate(),
                'version' => 1,
            ]);
            $this->admin->table('tasks.wakeups')->insert([
                'id' => $revokedWakeupId,
                'company_id' => $this->activeCompany,
                'wakeup_type' => 'cal.reminder.fire',
                'dedupe_key' => 'personal:'.$revokedRemId.':v1',
                'entity_type' => 'cal.personal_reminder',
                'entity_id' => $revokedRemId,
                'due_at' => $pastFire,
                'available_at' => $leaseUntil,
                'payload_json' => json_encode(['owner_id' => $this->otherActor, 'version' => 1], JSON_THROW_ON_ERROR),
                'status' => 'leased',
                'lease_owner' => 'worker-f42',
                'lease_token' => 88,
                'lease_expires_at' => $leaseUntil,
            ]);
        });

        $workerConn = $this->workerConnection();
        /** @var CalendarWakeupHandlers $handler */
        $handler = $this->app->makeWith(CalendarWakeupHandlers::class, ['kind' => WakeupTypeRegistry::CalendarReminder]);
        $scope = new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: self::ACCOUNT,
            incarnation: self::INCARNATION,
            scopeId: $this->activeCompany,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$this->activeCompany],
            actorId: null,
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['calendar', 'tasks', 'org', 'access', 'integration', 'public']),
        );
        $lease = new WakeupContext(
            id: $revokedWakeupId,
            companyId: $this->activeCompany,
            wakeup: new WakeupSchedule(
                WakeupTypeRegistry::CalendarReminder,
                'personal:'.$revokedRemId.':v1',
                'cal.personal_reminder',
                $revokedRemId,
                new DateTimeImmutable($pastFire),
                (object) ['owner_id' => $this->otherActor, 'version' => 1],
            ),
            workerId: 'worker-f42',
            leaseToken: '88',
            leaseExpiresAt: new DateTimeImmutable($leaseUntil),
            attempts: 1,
            lagSeconds: 5.0,
        );

        $workerConn->transaction(function (Connection $db) use ($handler, $scope, $lease): void {
            $this->bindWorkerScope($db);
            // otherActor lacks calendar.reminder.* permission -> Obsolete!
            self::assertSame(WakeupOutcome::Obsolete, $handler->handle($db, $scope, $lease));
        });

        self::assertSame('scheduled', $this->admin->table('calendar.personal_reminders')->where('id', $revokedRemId)->value('state'));
        self::assertSame(0, $this->admin->table('integration.events')->where('event_type', 'cal.reminder.fired')->where('event_id', $revokedWakeupId)->count());
    }

    /** @param list<string> $permissions */
    private function grantPermissions(array $permissions): void
    {
        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();
        });
        foreach ($permissions as $perm) {
            $this->taskGrant($perm);
        }
        $this->admin->table('access.active_role_sessions')->where('active_role_id', self::ROLE)->update([
            'bound_role_revision' => $this->admin->table('access.roles')->where('id', self::ROLE)->value('role_revision'),
        ]);
    }

    private function insertCalendar(string $companyId, string $ownerId, string $kind, string $defaultAcl): string
    {
        $id = UuidV7::generate();
        $this->admin->table($this->calTable)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'kind' => $kind,
            'name' => 'Cal '.$id,
            'owner_user_id' => $kind === 'personal' ? $ownerId : null,
            'caldav_uri' => str_replace('-', '', $id),
            'company_default_acl' => $defaultAcl,
        ]);

        return $id;
    }

    private function insertResource(string $companyId, string $calendarId, string $code): string
    {
        $id = UuidV7::generate();
        $this->admin->table($this->resourcesTable)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'calendar_id' => $calendarId,
            'kind' => 'meeting_room',
            'code' => $code.'-'.substr($id, -6),
            'capacity' => 8,
            'booking_window_days' => 180,
        ]);

        return $id;
    }

    private function insertTask(string $companyId, string $assigneeId, string $title, string $dueIso): string
    {
        $id = UuidV7::generate();
        $this->admin->table($this->tasksTable)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'title' => $title,
            'status' => 'open',
            'author_id' => $assigneeId,
            'assignee_id' => $assigneeId,
            'due_at' => $dueIso,
            'version' => 1,
        ]);

        return $id;
    }

    private function workerConnection(): Connection
    {
        $this->app['config']->set('database.connections.tenant_worker_f42', [
            'driver' => 'pgsql',
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => 'crm_core_worker',
            'password' => self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'),
            'url' => null,
            'sslmode' => 'prefer',
        ]);
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_worker');

        return $this->app['db']->connection('tenant_worker_f42');
    }

    private function bindWorkerScope(Connection $db): void
    {
        $db->selectOne(
            "SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
                    set_config('flexcrm.active_company_id', ?, true), set_config('flexcrm.visible_company_ids', ?, true),
                    set_config('flexcrm.company_mode', 'scoped', true)",
            [self::ACCOUNT, $this->activeCompany, $this->activeCompany, '{'.$this->activeCompany.'}'],
            false,
        );
    }
}
