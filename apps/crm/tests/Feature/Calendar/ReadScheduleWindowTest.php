<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Tests\Integration\CanonicalTaskHttpTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 5).'/modules/crm/Tasks/tests/Integration/CanonicalCreateTaskHttpTest.php';

#[Group('pg-integration')]
final class ReadScheduleWindowTest extends CanonicalTaskHttpTestCase
{
    private const string ENDPOINT = '/api/v1/calendar/workspace-window';

    private string $otherActor;
    private string $calTable;
    private string $sharesTable;
    private string $eventsTable;
    private string $instancesTable;
    private string $tasksTable;
    private string $projectsTable;

    protected function taskFeatures(): array
    {
        return parent::taskFeatures() + [
            'tasks.processes.enabled' => true,
            'projects.core.enabled' => true,
            'calendar.core.enabled' => true,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->otherActor = UuidV7::generate();
        $this->foreignCompany = UuidV7::generate();

        $hasV2Cal = (bool) $this->admin->scalar("SELECT pg_catalog.to_regclass('calendar.calendars') IS NOT NULL", [], false);
        $this->calTable = $hasV2Cal ? 'calendar.calendars' : 'office_ops.cal_calendars';
        $this->sharesTable = $hasV2Cal ? 'calendar.calendar_shares' : 'office_ops.cal_calendar_shares';
        $this->eventsTable = $hasV2Cal ? 'calendar.events' : 'office_ops.cal_events';
        $this->instancesTable = $hasV2Cal ? 'calendar.event_instances' : 'office_ops.cal_event_instances';
        $this->tasksTable = TaskTable::Tasks->qualified($this->admin);
        $this->projectsTable = 'projects.projects';

        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $rootPath = (string) $this->admin->table('org.org_companies')
                ->where('id', $this->activeCompany)
                ->value('path');
            $foreignLabel = OrgIdentifier::companyLabel($this->foreignCompany);
            $this->admin->table('org.org_companies')->insertOrIgnore([
                'id' => $this->foreignCompany,
                'name' => 'Foreign Test Co',
                'kind' => 'legal_entity',
                'is_holding_root' => false,
                'label' => $foreignLabel,
                'path' => ($rootPath !== '' ? $rootPath.'.' : '').$foreignLabel,
                'parent_company_id' => $this->activeCompany,
            ]);
            $this->admin->table('org.org_users')->insertOrIgnore([
                'id' => $this->otherActor,
                'email' => 'other-'.substr($this->otherActor, 0, 8).'@example.test',
                'full_name' => 'Other User',
                'is_company_owner' => false,
                'locale' => 'ru',
                'status' => 'active',
                'revocation_epoch' => 1,
            ]);
            $this->admin->table('org.org_company_members')->insertOrIgnore([
                'company_id' => $this->activeCompany,
                'user_id' => $this->otherActor,
            ]);
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();
        });
    }

    public function test_window_over_62_days_and_invalid_inputs_return_422_without_expanding(): void
    {
        $this->grantCalendarAndSyncSession(['calendar.event.view']);

        $overlong = $this->getWindow([
            'start' => '2026-12-01T00:00:00+04:00',
            'end' => '2027-02-01T00:00:01+04:00', // 62d + 1s
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
        ]);
        self::assertSame(422, $overlong->getStatusCode(), (string) $overlong->getContent());

        $badTz = $this->getWindow([
            'start' => '2026-12-01T00:00:00+04:00',
            'end' => '2026-12-02T00:00:00+04:00',
            'tzid' => 'Mars/Olympus',
            'sources' => ['calendar'],
        ]);
        self::assertSame(422, $badTz->getStatusCode());

        $unknownSource = $this->getWindow([
            'start' => '2026-12-01T00:00:00+04:00',
            'end' => '2026-12-02T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar', 'unknown_layer'],
        ]);
        self::assertSame(422, $unknownSource->getStatusCode());

        $badCursor = $this->getWindow([
            'start' => '2026-12-01T00:00:00+04:00',
            'end' => '2026-12-02T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
            'cursors' => ['calendar' => 'not-a-valid-cursor'],
        ]);
        self::assertSame(422, $badCursor->getStatusCode());

        // Exactly 62 days is allowed.
        $exact62 = $this->getWindow([
            'start' => '2026-12-01T00:00:00+04:00',
            'end' => '2027-02-01T00:00:00+04:00', // exactly 62d
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
        ]);
        self::assertSame(200, $exact62->getStatusCode(), (string) $exact62->getContent());
        $body = self::json($exact62, 200);
        self::assertFalse($body['partial']);
        self::assertSame('ready', $body['sources']['calendar']['state']);
    }

    public function test_actor_without_any_source_capability_receives_403(): void
    {
        $this->grantCalendarAndSyncSession([]);

        $response = $this->getWindow([
            'start' => '2026-12-17T00:00:00+04:00',
            'end' => '2026-12-18T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar', 'tasks', 'projects'],
        ]);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_busy_only_masking_and_private_events_never_leak_details(): void
    {
        $ownCal = $this->insertCalendar($this->activeCompany, self::ACTOR, 'personal', 'none');
        $sharedViewCal = $this->insertCalendar($this->activeCompany, $this->otherActor, 'personal', 'none');
        $this->shareCalendar($this->activeCompany, $sharedViewCal, 'user', self::ACTOR, 'view');

        $this->insertEvent($this->activeCompany, $ownCal, 'My Opaque Meeting', 'default', 'opaque', '2026-12-17T10:00:00+04:00', '2026-12-17T11:00:00+04:00');
        $this->insertEvent($this->activeCompany, $sharedViewCal, 'Secret Salary Review', 'private', 'opaque', '2026-12-17T12:00:00+04:00', '2026-12-17T13:00:00+04:00');
        $this->insertEvent($this->activeCompany, $sharedViewCal, 'Secret Free Note', 'private', 'transparent', '2026-12-17T14:00:00+04:00', '2026-12-17T15:00:00+04:00');
        $this->insertEvent($this->activeCompany, $sharedViewCal, 'Public Team Sync', 'public', 'opaque', '2026-12-17T16:00:00+04:00', '2026-12-17T17:00:00+04:00');

        // Case 1: view_busy ONLY caller sees everything masked without titles or transparent events.
        $this->grantCalendarAndSyncSession(['calendar.event.view_busy']);
        $busyRes = self::json($this->getWindow([
            'start' => '2026-12-17T00:00:00+04:00',
            'end' => '2026-12-18T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
        ]), 200);
        $busyItems = $busyRes['sources']['calendar']['items'];
        self::assertCount(3, $busyItems);
        foreach ($busyItems as $item) {
            self::assertSame('busy_block', $item['kind']);
            self::assertTrue($item['busyOnly']);
            self::assertTrue($item['busy']);
            self::assertSame([], $item['allowedActions']);
            self::assertArrayNotHasKey('title', $item);
            self::assertArrayNotHasKey('subjectRef', $item);
        }

        // Case 2: calendar.event.view caller sees own & public details, private opaque masked, private transparent hidden.
        $this->grantCalendarAndSyncSession(['calendar.event.view']);
        $viewRes = self::json($this->getWindow([
            'start' => '2026-12-17T00:00:00+04:00',
            'end' => '2026-12-18T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
        ]), 200);
        $viewItems = $viewRes['sources']['calendar']['items'];
        self::assertCount(3, $viewItems);

        self::assertSame('event', $viewItems[0]['kind']);
        self::assertSame('My Opaque Meeting', $viewItems[0]['title']);
        self::assertFalse($viewItems[0]['busyOnly']);
        self::assertSame(['open_owner', 'edit'], $viewItems[0]['allowedActions']);

        self::assertSame('busy_block', $viewItems[1]['kind']);
        self::assertTrue($viewItems[1]['busyOnly']);
        self::assertArrayNotHasKey('title', $viewItems[1]);
        self::assertSame([], $viewItems[1]['allowedActions']);

        self::assertSame('event', $viewItems[2]['kind']);
        self::assertSame('Public Team Sync', $viewItems[2]['title']);
        self::assertSame(['open_owner'], $viewItems[2]['allowedActions']);
    }

    public function test_partial_failure_isolates_tasks_timeout_and_preserves_calendar_and_projects(): void
    {
        $cal = $this->insertCalendar($this->activeCompany, self::ACTOR, 'personal', 'none');
        $this->insertEvent($this->activeCompany, $cal, 'Standing Meeting', 'default', 'opaque', '2026-12-17T09:00:00+04:00', '2026-12-17T10:00:00+04:00');
        $this->insertProject($this->activeCompany, self::ACTOR, 'Launch Stand', 'internal_company', '2026-12-15', '2026-12-20');

        $this->grantCalendarAndSyncSession(['calendar.event.view', 'tasks.task.view', 'projects.project.view']);

        // Inject PostgreSQL statement timeout (57014) only on tasks queries.
        $this->app['events']->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'tasks.tasks') || str_contains($query->sql, 'tasks.tsk_tasks')) {
                $pdoErr = new PDOException('canceling statement due to statement timeout', 0);
                $pdoErr->errorInfo = ['57014', 0, 'canceling statement due to statement timeout'];
                throw new QueryException($query->connectionName, $query->sql, $query->bindings, $pdoErr);
            }
        });

        $body = self::json($this->getWindow([
            'start' => '2026-12-17T00:00:00+04:00',
            'end' => '2026-12-18T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar', 'tasks', 'projects'],
        ]), 200);

        self::assertTrue($body['partial']);
        self::assertSame('ready', $body['sources']['calendar']['state']);
        self::assertCount(1, $body['sources']['calendar']['items']);
        self::assertSame('timeout', $body['sources']['tasks']['state']);
        self::assertTrue($body['sources']['tasks']['retryable']);
        self::assertSame([], $body['sources']['tasks']['items']);
        self::assertSame('ready', $body['sources']['projects']['state']);
        self::assertCount(1, $body['sources']['projects']['items']);
    }

    public function test_tasks_fls_masks_planned_start_and_estimated_seconds_and_projects_span_respects_visibility(): void
    {
        $projectA = $this->insertProject($this->activeCompany, self::ACTOR, 'Visible Project', 'internal_company', '2026-12-16', '2026-12-22');
        $this->insertProject($this->activeCompany, $this->otherActor, 'Private Hidden Project', 'private', '2026-12-16', '2026-12-22');
        $foreignProject = $this->insertProject($this->foreignCompany, self::ACTOR, 'Foreign Co Project', 'internal_company', '2026-12-16', '2026-12-22');

        $taskId = $this->insertTask($this->activeCompany, self::ACTOR, 'Planned & Due Task', $projectA, '2026-12-17T09:00:00+04:00', '2026-12-17T18:00:00+04:00', 7200);
        $this->insertTask($this->activeCompany, self::ACTOR, 'Other Unlinked Task', null, null, '2026-12-17T12:00:00+04:00', 0);
        $this->insertTask($this->foreignCompany, self::ACTOR, 'Foreign Co Task', $foreignProject, '2026-12-17T09:00:00+04:00', '2026-12-17T15:00:00+04:00', 3600);

        // Allow only due_at (hide planned_start_at & estimated_seconds) -> no task_planned item leaks!
        $this->grantCalendarAndSyncSession(['projects.project.view']);
        $this->taskGrant('tasks.task.view', [
            'default_mode' => 'hidden',
            'fields' => array_fill_keys(['id', 'title', 'status', 'due_at', 'project_id', 'version'], ['mode' => 'read_only']),
        ]);
        $this->syncSessionRevision();

        $res1 = self::json($this->getWindow([
            'start' => '2026-12-17T00:00:00+04:00',
            'end' => '2026-12-18T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['tasks', 'projects'],
            'projectId' => $projectA,
        ]), 200);

        $taskItems1 = $res1['sources']['tasks']['items'];
        self::assertCount(1, $taskItems1);
        self::assertSame($taskId, $taskItems1[0]['id']);
        self::assertSame('task_due', $taskItems1[0]['kind']);
        self::assertTrue($taskItems1[0]['isPoint']);
        self::assertArrayNotHasKey('busy', $taskItems1[0]);
        self::assertArrayNotHasKey('estimatedSeconds', $taskItems1[0]);

        $projItems = $res1['sources']['projects']['items'];
        self::assertCount(1, $projItems);
        self::assertSame('project_span', $projItems[0]['kind']);
        self::assertSame('Visible Project', $projItems[0]['title']);
        self::assertSame('2026-12-16', $projItems[0]['startsOn']);
        self::assertSame('2026-12-22', $projItems[0]['endsOn']);
        self::assertArrayNotHasKey('busy', $projItems[0]);

        // Allow planned_start_at + estimated_seconds (hide due_at) -> task_planned emitted with end = start + 7200s, NO task_due!
        $this->taskGrant('tasks.task.view', [
            'default_mode' => 'hidden',
            'fields' => array_fill_keys(['id', 'title', 'status', 'planned_start_at', 'estimated_seconds', 'version'], ['mode' => 'read_only']),
        ]);
        $this->syncSessionRevision();

        $res2 = self::json($this->getWindow([
            'start' => '2026-12-17T00:00:00+04:00',
            'end' => '2026-12-18T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['tasks'],
            'projectId' => $projectA,
        ]), 200);

        $taskItems2 = $res2['sources']['tasks']['items'];
        self::assertCount(1, $taskItems2);
        self::assertSame('task_planned', $taskItems2[0]['kind']);
        self::assertSame('2026-12-17T09:00:00+04:00', $taskItems2[0]['start']);
        self::assertSame('2026-12-17T11:00:00+04:00', $taskItems2[0]['end']);
        self::assertSame(7200, $taskItems2[0]['estimatedSeconds']);
    }

    public function test_cross_midnight_month_boundary_dedup_and_cursor_pagination(): void
    {
        $cal = $this->insertCalendar($this->activeCompany, self::ACTOR, 'personal', 'none');
        // Crosses midnight on month boundary.
        $crossId = $this->insertEvent($this->activeCompany, $cal, 'New Year Ops', 'default', 'opaque', '2026-12-31T23:30:00+04:00', '2027-01-01T00:30:00+04:00');
        // Starts exactly at exclusive window end -> must NOT be in Dec window.
        $janId = $this->insertEvent($this->activeCompany, $cal, 'Jan Boundary', 'default', 'opaque', '2027-01-01T00:00:00+04:00', '2027-01-01T01:00:00+04:00');

        $t1 = $this->insertTask($this->activeCompany, self::ACTOR, 'Task 1', null, null, '2026-12-20T10:00:00+04:00', 0);
        $t2 = $this->insertTask($this->activeCompany, self::ACTOR, 'Task 2', null, null, '2026-12-20T10:00:00+04:00', 0);
        $t3 = $this->insertTask($this->activeCompany, self::ACTOR, 'Task 3', null, null, '2026-12-21T10:00:00+04:00', 0);

        $this->grantCalendarAndSyncSession(['calendar.event.view', 'tasks.task.view']);

        $dec = self::json($this->getWindow([
            'start' => '2026-12-01T00:00:00+04:00',
            'end' => '2027-01-01T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
        ]), 200);
        self::assertSame([$crossId], array_column($dec['sources']['calendar']['items'], 'id'));

        $jan = self::json($this->getWindow([
            'start' => '2027-01-01T00:00:00+04:00',
            'end' => '2027-02-01T00:00:00+04:00',
            'tzid' => 'Europe/Astrakhan',
            'sources' => ['calendar'],
        ]), 200);
        self::assertEqualsCanonicalizing([$janId, $crossId], array_column($jan['sources']['calendar']['items'], 'id'));

        // Cursor pagination across tasks with limit=1 and tie-break on same timestamp.
        $seen = [];
        $cursor = null;
        do {
            $query = [
                'start' => '2026-12-01T00:00:00+04:00',
                'end' => '2027-01-01T00:00:00+04:00',
                'tzid' => 'Europe/Astrakhan',
                'sources' => ['tasks'],
                'limit' => 1,
            ];
            if ($cursor !== null) {
                $query['cursors'] = ['tasks' => $cursor];
            }
            $page = self::json($this->getWindow($query), 200);
            foreach ($page['sources']['tasks']['items'] as $item) {
                self::assertNotContains($item['id'], $seen, 'Duplicate item across cursor pages.');
                $seen[] = $item['id'];
            }
            $cursor = $page['sources']['tasks']['nextCursor'];
        } while ($cursor !== null);

        self::assertEqualsCanonicalizing([$t1, $t2, $t3], $seen);
    }

    /** @param array<string, mixed> $query */
    private function getWindow(array $query): Response
    {
        return $this->accessRequest('GET', self::ENDPOINT.'?'.http_build_query($query), raw: '');
    }

    /** @param list<string> $permissions */
    private function grantCalendarAndSyncSession(array $permissions): void
    {
        $this->admin->transaction(function (): void {
            $this->bindFixtureScope($this->admin);
            $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->delete();
        });
        foreach ($permissions as $perm) {
            $this->taskGrant($perm);
        }
        $this->syncSessionRevision();
    }

    private function syncSessionRevision(): void
    {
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
            'owner_user_id' => $ownerId,
            'caldav_uri' => str_replace('-', '', $id),
            'company_default_acl' => $defaultAcl,
        ]);

        return $id;
    }

    private function shareCalendar(string $companyId, string $calendarId, string $granteeType, string $granteeId, string $level): void
    {
        $this->admin->table($this->sharesTable)->insert([
            'company_id' => $companyId,
            'calendar_id' => $calendarId,
            'grantee_type' => $granteeType,
            'grantee_id' => $granteeId,
            'access_level' => $level,
        ]);
    }

    private function insertEvent(
        string $companyId,
        string $calendarId,
        string $title,
        string $visibility,
        string $transparency,
        string $startIso,
        string $endIso,
    ): string {
        $id = UuidV7::generate();
        $start = (new DateTimeImmutable($startIso))->setTimezone(new DateTimeZone('UTC'));
        $end = (new DateTimeImmutable($endIso))->setTimezone(new DateTimeZone('UTC'));
        $duration = max(1, $end->getTimestamp() - $start->getTimestamp());

        $this->admin->table($this->eventsTable)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'calendar_id' => $calendarId,
            'ical_uid' => $id,
            'title' => $title,
            'status' => 'confirmed',
            'visibility' => $visibility,
            'transparency' => $transparency,
            'timezone' => 'Europe/Astrakhan',
            'dtstart_local' => $start->setTimezone(new DateTimeZone('Europe/Astrakhan'))->format('Y-m-d H:i:s'),
            'dtstart_utc' => $start->format(DATE_ATOM),
            'starts_at_utc' => $start->format(DATE_ATOM),
            'ends_at_utc' => $end->format(DATE_ATOM),
            'duration_seconds' => $duration,
            'tzdata_version' => '2026a',
            'version' => 1,
        ]);

        $this->admin->table($this->instancesTable)->insert([
            'company_id' => $companyId,
            'calendar_id' => $calendarId,
            'event_id' => $id,
            'recurrence_id_utc' => $start->format(DATE_ATOM),
            'starts_at' => $start->format(DATE_ATOM),
            'ends_at' => $end->format(DATE_ATOM),
            'buffered_slot' => sprintf('[%s,%s)', $start->format(DATE_ATOM), $end->format(DATE_ATOM)),
            'status' => 'confirmed',
            'transparency' => $transparency,
        ]);

        return $id;
    }

    private function insertProject(
        string $companyId,
        string $ownerId,
        string $title,
        string $visibility,
        string $startsOn,
        string $endsOn,
    ): string {
        $id = UuidV7::generate();
        $this->admin->table($this->projectsTable)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'code' => 'P'.strtoupper(substr(str_replace('-', '', $id), -7)),
            'title' => $title,
            'kind' => 'project',
            'visibility' => $visibility,
            'status' => 'active',
            'owner_user_id' => $ownerId,
            'drive_id' => UuidV7::generate(),
            'chat_space_id' => UuidV7::generate(),
            'feed_group_id' => UuidV7::generate(),
            'provisioning_state' => 'ready',
            'custom_fields' => json_encode(['startsOn' => $startsOn, 'endsOn' => $endsOn], JSON_THROW_ON_ERROR),
            'version' => 1,
        ]);

        return $id;
    }

    private function insertTask(
        string $companyId,
        string $assigneeId,
        string $title,
        ?string $projectId,
        ?string $plannedStartIso,
        ?string $dueIso,
        int $estimatedSeconds,
    ): string {
        $id = UuidV7::generate();
        $data = [
            'id' => $id,
            'company_id' => $companyId,
            'project_id' => $projectId,
            'title' => $title,
            'status' => 'open',
            'author_id' => $assigneeId,
            'assignee_id' => $assigneeId,
            'planned_start_at' => $plannedStartIso,
            'due_at' => $dueIso,
            'estimated_seconds' => $estimatedSeconds,
            'version' => 1,
        ];
        if ($projectId !== null) {
            $taskProjectsTable = TaskTable::Projects->qualified($this->admin);
            $this->admin->table($taskProjectsTable)->insertOrIgnore([
                'id' => $projectId,
                'company_id' => $companyId,
                'code' => 'P'.strtoupper(substr(str_replace('-', '', $projectId), -7)),
                'name' => 'Proj '.$projectId,
                'owner_id' => $assigneeId,
                'status' => 'active',
            ]);
        }
        $this->admin->table($this->tasksTable)->insert($data);

        return $id;
    }
}
