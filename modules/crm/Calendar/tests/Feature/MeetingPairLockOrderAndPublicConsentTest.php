<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Feature;

use App\Tenancy\CalendarCredentialAdmission;
use DateTimeImmutable;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\Calendar\Contracts\PublicBookingRateLimiter;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use PDOException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Laravel\Http\ContextRequestBoundary;

require_once dirname(__DIR__, 5).'/apps/crm/tests/Feature/OrgStructure/OrgRestApiTest.php';

final class MeetingPairLockOrderAndPublicConsentTest extends OrgHttpPostgresTestCase
{
    private string $calendarRole;
    private array $calendarSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin->unprepared('SET ROLE crm_core_migrator');
        try {
            (new SystemRoleCatalogSeeder($this->admin))->run();
        } finally {
            $this->admin->unprepared('RESET ROLE');
        }
        $this->calendarRole = $this->admin->table('access.acc_roles')->where('code', 'company_owner')->where('is_system', true)->value('id');
        $this->calendarSession = $this->insertWebSession($this->calendarRole, self::ACTOR);
        $this->app->instance(PublicBookingRateLimiter::class, $this->createStub(PublicBookingRateLimiter::class));
    }

    public function testBookingAndDavCredentialsEnterTheRealHttpKernel(): void
    {
        $calendar = $this->calendar();
        $this->assertJson(200, $this->authorized('GET', '/api/v1/calendars/'.$calendar, []));
        $type = $this->assertJson(201, $this->authorized('POST', '/api/v1/calendar/booking-types', [
            'slug' => 'consultation', 'assignment_mode' => 'round_robin', 'fixed_hosts' => [],
            'round_robin' => [self::ACTOR => 100],
            'pdn_consent_version' => 'v1', 'pdn_consent_text_sha256' => hash('sha256', 'consent'),
        ]));
        $start = new DateTimeImmutable('+2 days');
        $path = '/api/v1/public/booking/'.$type['public_token'];
        $query = http_build_query(['from' => $start->format(DATE_ATOM), 'until' => $start->modify('+30 minutes')->format(DATE_ATOM)]);
        $slots = $this->assertJson(200, $this->anonymous('GET', $path.'/slots?'.$query));
        self::assertCount(1, $slots['slots']);
        $hold = $this->assertJson(201, $this->anonymous('POST', $path.'/hold', ['starts_at' => $start->format(DATE_ATOM)]));
        $confirm = array_intersect_key($hold, ['id' => true, 'hold_token' => true]);
        $denied = $this->assertJson(422, $this->anonymous('POST', $path.'/confirm', $confirm));
        self::assertSame('cal.booking.consent_required', $denied['error_code']);
        $this->assertJson(200, $this->anonymous('POST', $path.'/confirm', $confirm + ['pdn_consent' => true, 'pdn_consent_version' => 'v1']));

        $password = $this->assertJson(201, $this->authorized('POST', '/api/v1/calendar/caldav-password', []))['app_password'];
        $davPath = 'https://localhost/caldav/calendars/'.self::ACTOR.'/'.$calendar.'/';
        $dav = $this->anonymous('PROPFIND', $davPath, server: ['PHP_AUTH_USER' => self::ACTOR, 'PHP_AUTH_PW' => $password,
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode(self::ACTOR.':'.$password), 'HTTP_DEPTH' => '0']);
        self::assertSame(207, $dav->getStatusCode(), (string) $dav->getContent());
        self::assertSame(401, $this->anonymous('PROPFIND', $davPath, server: ['PHP_AUTH_USER' => self::ACTOR,
            'PHP_AUTH_PW' => str_repeat('0', 64)])->getStatusCode());
    }

    public function testEventReadPolicyProjectsListsAndMutationResponses(): void
    {
        $calendar = $this->calendar();
        $start = new DateTimeImmutable('+3 days UTC');
        $event = $this->assertJson(201, $this->authorized('POST', '/api/v1/calendar/events', [
            'calendar_id' => $calendar, 'title' => 'Planning', 'description' => 'Confidential field',
            'dtstart_local' => $start->format('Y-m-d H:i:s'), 'timezone' => 'UTC', 'duration_seconds' => 1800,
            'reminders' => [30],
        ]));
        self::assertSame(1, $this->admin->table('office_ops.cal_reminders')->where('event_id', $event['id'])->whereNotNull('wakeup_id')->count());
        $role = UuidV7::generate();
        $this->insertAccessRole($role, 'calendar_limited', [
            'cal.event.view' => ['fields' => ['default_mode' => 'read_only', 'explicit_deny' => ['title', 'description']]],
            'cal.event.edit' => [],
        ]);
        $session = $this->insertWebSession($role, self::ACTOR);
        $path = '/api/v1/calendar/events/'.$event['id'];
        $window = http_build_query(['calendar_id' => $calendar, 'from' => $start->modify('-1 hour')->format(DATE_ATOM),
            'until' => $start->modify('+1 hour')->format(DATE_ATOM)]);
        $get = $this->assertJson(200, $this->authorized('GET', $path, [], $role, 'calendar_limited', $session));
        $list = $this->assertJson(200, $this->authorized('GET', '/api/v1/calendar/events?'.$window, [], $role, 'calendar_limited', $session));
        $write = $this->assertJson(200, $this->authorized('PATCH', $path, ['duration_seconds' => 1200], $role, 'calendar_limited', $session));
        foreach ([$get, $list[0], $write] as $projection) {
            self::assertSame($event['id'], $projection['id']);
            self::assertArrayNotHasKey('title', $projection);
            self::assertArrayNotHasKey('description', $projection);
        }
    }

    public function testConcurrentDealActivityAndCalendarEditsUseTheSameFenceAndCommitTimeline(): void
    {
        $calendar = $this->calendar();
        $deal = $this->deal();
        $start = new DateTimeImmutable('+3 days UTC');
        $meeting = $this->assertJson(201, $this->authorized('POST', '/api/v1/calendar/events', [
            'calendar_id' => $calendar, 'title' => 'Initial meeting',
            'dtstart_local' => $start->format('Y-m-d H:i:s'), 'timezone' => 'UTC', 'duration_seconds' => 1800,
            'crm_entity' => ['id' => $deal, 'type' => 'deal'],
        ]));
        $activity = $meeting['paired_crm_activity_id'];
        $path = '/api/v1/crm/activities/'.$activity;
        $edit = ['starts_at' => $start->modify('+1 hour')->format(DATE_ATOM)];
        $epoch = $this->epoch();
        foreach ($this->app['db']->getConnections() as $connection) {
            $connection->disconnect();
        }

        $barrier = tempnam(sys_get_temp_dir(), 'calendar-pair-');
        self::assertIsString($barrier);
        $child = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $child);
        if ($child === 0) {
            try {
                self::waitFor($barrier, 'locked');
                $this->app = $this->bootRuntime(static fn (array $route) => (new PostgresConnector())->connect($route),
                    routeOverrides: ['host' => $this->host, 'port' => $this->port, 'database' => $this->database],
                    password: self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_RUNTIME'));
                $response = $this->authorized('PATCH', $path, $edit, epoch: $epoch);
                file_put_contents($barrier, json_encode([$response->getStatusCode(), $response->getContent()], JSON_THROW_ON_ERROR), LOCK_EX);
                exit(0);
            } catch (\Throwable $failure) {
                file_put_contents($barrier, json_encode([0, $failure->getMessage()], JSON_THROW_ON_ERROR), LOCK_EX);
                exit(1);
            }
        }

        $armed = true;
        $winner = null;
        $loser = null;
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($barrier, &$armed, &$loser): void {
            if ($armed && str_contains($query->sql, 'pg_catalog.pg_try_advisory_xact_lock(9010')) {
                $armed = false;
                file_put_contents($barrier, 'locked', LOCK_EX);
                $loser = self::waitFor($barrier, 'result');
            }
        });
        try {
            $winner = $this->authorized('PATCH', '/api/v1/calendar/events/'.$meeting['id'], ['title' => 'Calendar winner'], epoch: $epoch);
        } finally {
            pcntl_waitpid($child, $childStatus);
            unlink($barrier);
        }
        $this->assertJson(200, $winner);
        self::assertSame(0, pcntl_wexitstatus($childStatus), (string) $loser);
        [$status, $content] = json_decode((string) $loser, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(409, $status, $content);
        self::assertStringContainsString('command_in_progress', $content);
        self::assertStringNotContainsString('40P01', $content);
        self::assertTrue($this->admin->table('crm.crm_timeline')->where(['source_ref_id' => $activity, 'title' => 'Calendar winner'])->exists());

        $this->assertJson(200, $this->authorized('PATCH', $path, $edit));
        $saved = $this->admin->table('office_ops.cal_events')->where('id', $meeting['id'])->sole();
        self::assertSame($edit['starts_at'], (new DateTimeImmutable($saved->dtstart_utc))->format(DATE_ATOM));
        self::assertTrue($this->admin->table('crm.crm_timeline')->where([
            'source_ref_id' => $activity, 'source_module' => 'crm', 'entry_type' => 'activity.meeting',
        ])->whereNull('hidden_at')->exists());
    }

    public function testExternalGuestConfirmationWithoutConsentFailsUnderRuntimeRole(): void
    {
        $db = $this->runtimePdo();
        $db->beginTransaction();
        try {
            $db->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
                set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.actor_id', ?, true)")
                ->execute([self::ACCOUNT, self::COMPANY, '{'.self::COMPANY.'}', self::ACTOR]);
            $type = $db->prepare("INSERT INTO office_ops.cal_booking_types
                (company_id, slug, public_token, assignment_mode, pdn_consent_version, pdn_consent_text_sha256)
                VALUES (?, 'consultation', ?, 'single', 'v1', ?) RETURNING id");
            $hash = hash('sha256', self::COMPANY);
            $type->execute([self::COMPANY, $hash, $hash]);
            $db->prepare("INSERT INTO office_ops.cal_booking_holds
                (company_id, booking_type_id, booking_group_id, assigned_host_user_id, slot, status, held_until, guest_capability_hash)
                VALUES (?, ?, ?, ?, tstzrange(now(), now() + interval '30 minutes', '[)'), 'confirmed', now(), ?)")
                ->execute([self::COMPANY, $type->fetchColumn(), UuidV7::generate(), self::ACTOR, $hash]);
            self::fail('Expected mandatory consent CHECK to reject confirmation.');
        } catch (PDOException $error) {
            self::assertSame('23514', $error->errorInfo[0]);
        } finally {
            $db->rollBack();
        }
    }

    private function calendar(): string
    {
        return $this->assertJson(201, $this->authorized('POST', '/api/v1/calendars', ['name' => 'Personal', 'is_default' => true]))['id'];
    }

    private function deal(): string
    {
        $pipeline = UuidV7::generate();
        $stage = UuidV7::generate();
        $deal = UuidV7::generate();
        $this->admin->table('crm.crm_pipelines')->insert(['id' => $pipeline, 'company_id' => self::COMPANY,
            'entity_type' => 'deal', 'code' => 'calendar', 'name' => 'Calendar pipeline']);
        $this->admin->table('crm.crm_stages')->insert(['id' => $stage, 'company_id' => self::COMPANY, 'pipeline_id' => $pipeline,
            'code' => 'new', 'name' => 'New', 'semantics' => 'open', 'win_probability' => 0, 'default_forecast_category' => 'pipeline']);
        $this->admin->table('crm.crm_deals')->insert(['id' => $deal, 'company_id' => self::COMPANY, 'pipeline_id' => $pipeline,
            'stage_id' => $stage, 'title' => 'Calendar deal', 'owner_id' => self::ACTOR]);

        return $deal;
    }

    private function authorized(string $method, string $path, array $input, ?string $role = null, string $slug = 'company_owner',
        ?array $session = null, ?int $epoch = null): Response
    {
        $role ??= $this->calendarRole;
        $session ??= $this->calendarSession;
        $epoch ??= $this->epoch();
        $request = self::makeRequest($method, $path, $input);
        $permissions = ['cal.calendar.view', 'cal.calendar.edit', 'cal.booking.manage', 'cal.dav.use',
            'cal.event.create', 'cal.event.view', 'cal.event.edit', 'crm.deal.edit'];
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            self::ACCOUNT, self::COMPANY, self::ACTOR, $role, 'spa', self::ACTOR, $session['access_epoch'], 1, $epoch, $permissions,
            sessionEpoch: 1, roleRevision: $session['revision'], sessionKey: $session['key'], assignableRoleIds: [$role],
        ));

        return $this->dispatch($request, $this->selection($this->scopeRef([
            'activeRoleId' => $role, 'activeRoleSlug' => $slug, 'orgEpoch' => (string) $epoch,
        ])));
    }

    private function anonymous(string $method, string $path, array $input = [], array $server = []): Response
    {
        $request = self::makeRequest($method, $path, $input, $server);
        $kernel = $this->app->make(Kernel::class);
        $middleware = $kernel->getGlobalMiddleware();
        $kernel->setGlobalMiddleware(array_values(array_diff($middleware, [
            ContextRequestBoundaryMiddleware::class, CalendarCredentialAdmission::class,
        ])));
        try {
            return $this->app->make(CalendarCredentialAdmission::class)->handle($request, fn (Request $request): Response =>
                $this->app->make(ContextRequestBoundary::class)->handle($request, $kernel));
        } finally {
            $kernel->setGlobalMiddleware($middleware);
        }
    }

    private static function makeRequest(string $method, string $path, array $input, array $server = []): Request
    {
        return Request::create($path, $method, server: $server + [
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => UuidV7::generate(),
        ], content: json_encode((object) $input, JSON_THROW_ON_ERROR));
    }

    private function assertJson(int $status, Response $response): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function waitFor(string $path, string $state): string
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $data = file_get_contents($path);
            if (($state === 'locked' && $data === 'locked') || ($state === 'result' && str_starts_with((string) $data, '['))) {
                return $data;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Calendar pair test timed out waiting for '.$state.'.');
    }
}
