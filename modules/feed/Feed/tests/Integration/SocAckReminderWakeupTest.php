<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\SafeTenantRuntime;
use FlexChassis\Testing\ServiceComponentTestCase;
use FlexChassis\Wire\Client\{WireClient, WireTransportInterface};
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\{WireProtocol, WireRequest, WireResponse};
use FlexCrm\Modules\Feed\Application\Ports\{FeedEntitlements, FeedTransaction, ReminderWakeupPort};
use FlexCrm\Modules\Feed\Application\Services\AnnouncementReminders;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\{AckReminder, FeedAccess};
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedWorker;
use FlexCrm\Modules\Feed\Infrastructure\Wire\{FeedWireClient, WireReminderWakeups};
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryRepositoryPort;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\{ExecuteWakeupAction, ScheduleWakeupAction};
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\{PgWakeupRepository, PublishWakeupDueHandler, WakeupClaimer, WakeupWireCommandRepository};
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use FlexCrm\Modules\Tasks\Presentation\Wire\WakeupScheduleWireController;
use Illuminate\Contracts\Cache\{Factory, Repository};
use Illuminate\Database\{DatabaseManager, PostgresConnection, QueryException};
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Support/FeedPostgresFixture.php';
require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

#[Group('postgres')]
final class SocAckReminderWakeupTest extends ServiceComponentTestCase
{
    public function testThreeSignedWakeupsCompleteAndReachTheCommsWorker(): void
    {
        $db = $this->runtimeConnection();
        $principal = FeedPostgresFixture::access($db, ['soc.post.publish_company'], roleSlug: 'company_owner');
        $scope = $principal->scope;
        $company = $principal->companyId();
        $post = new FeedPost(FeedPostgresFixture::id(), 'announcement', 'Cross-cell wakeups', null, 'company.feed', $company, null, true);
        $recipient = FeedPostgresFixture::id();
        $published = new DateTimeImmutable('-8 days', new \DateTimeZone('UTC'));
        $this->app->make(FeedTransaction::class)->run($scope, function () use ($principal, $db, $post, $recipient, $published): void {
            $stamp = $published->format(DATE_ATOM);
            $db->insert("INSERT INTO social.feed_post_meta
                (post_id, company_id, surface_kind, surface_target_id, kind, requires_ack, author_id, published_at)
                VALUES (?, ?, 'company.feed', ?, 'announcement', true, ?, ?)",
                [$post->id, $principal->companyId(), $principal->companyId(), $principal->actorId(), $stamp]);
            $db->table('social.feed_announcement_targets')->insert([
                'post_id' => $post->id, 'company_id' => $principal->companyId(), 'user_id' => $recipient, 'enrolled_at' => $stamp,
            ]);
        });

        try {
            $db->scalar('SELECT count(*) FROM tasks.sys_wakeups', [], false);
            self::fail('Comms has direct access to tasks.sys_wakeups.');
        } catch (QueryException $error) {
            self::assertSame('42501', $error->errorInfo[0]);
        }

        $crmRuntime = FeedPostgresFixture::connect($db, 'crm_core_runtime');
        $crmWorker = FeedPostgresFixture::connect($db, 'crm_core_worker');
        $commsWorker = FeedPostgresFixture::connect($db, 'comms_social_worker');
        $admin = FeedPostgresFixture::connect($db, (string) getenv('TEST_PGUSERNAME'), admin: true);
        $access = new FeedAccess($scope, $principal->capabilities, array_replace(WireFixture::claims(), [
            'issuer_cell' => 'comms', 'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation,
            'company_id' => $company, 'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug,
        ]));
        $this->app->instance(ReminderWakeupPort::class, $this->wire($db, $crmRuntime, $scope));
        $this->app->instance(FeedEntitlements::class, $this->createStub(FeedEntitlements::class));
        self::assertTrue($this->app->make(AnnouncementReminders::class)->dispatch($access, $post->id));

        $runtime = $this->app->make(SafeTenantRuntime::class);
        $claimer = new WakeupClaimer();
        $leases = $runtime->run($crmWorker, $scope, fn (): array =>
            $claimer->claim($crmWorker, 'p63-ack-worker', [WakeupTypeRegistry::AckReminder], 100, 60));
        $leases = array_values(array_filter($leases, static fn ($lease): bool => $lease->wakeup->entityId === $post->id));
        self::assertCount(3, $leases);
        foreach ($leases as $i => $lease) {
            $count = $i + 1;
            self::assertSame(AckReminder::sourceId($post->id, $count), $lease->wakeup->dedupeKey);
            self::assertEquals($published->modify('+'.AckReminder::HOURS[$count].' hours'), $lease->wakeup->dueAt);
            $runtime->run($crmWorker, $scope, fn () => (new ExecuteWakeupAction($claimer))->execute(
                $crmWorker, $scope, $lease, new PublishWakeupDueHandler(),
            ));
            self::assertSame('done', $runtime->run($crmRuntime, $scope, fn () => $crmRuntime->scalar(
                'SELECT status FROM tasks.sys_wakeups WHERE id = ?', [$lease->id], false,
            )));
        }

        $manager = $this->app->make(DatabaseManager::class);
        $original = $manager->connection('pgsql');
        $manager->setDefaultConnection('pgsql');
        $workerConfig = array_replace($original->getConfig(), [
            'username' => 'comms_social_worker',
            'password' => getenv('FLEXCRM_DB_PASSWORD_COMMS_SOCIAL_WORKER'),
        ]);
        $config = $this->app->make('config');
        $originalConfig = $config->get('database.connections.pgsql');
        $variables = [
            'FLEXCRM_FEED_ACCOUNT_ID' => $scope->accountId,
            'FLEXCRM_FEED_TENANT_INCARNATION' => $scope->incarnation,
            'FLEXCRM_FEED_TENANT_RESOURCE_REF' => $scope->binding->resourceRef,
            'FLEXCRM_FEED_TENANT_RECOVERY_GENERATION' => $scope->binding->recoveryGeneration,
        ];
        $previous = [];
        foreach ($variables as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        try {
            $manager->purge('pgsql');
            $config->set('database.connections.pgsql', $workerConfig);
            self::assertSame($commsWorker->scalar('SELECT current_user'), $manager->connection('pgsql')->scalar('SELECT current_user'));
            self::assertGreaterThanOrEqual(3, $this->app->make(FeedWorker::class)->consume('p63-comms-worker'));
        } finally {
            $manager->purge('pgsql');
            $config->set('database.connections.pgsql', $originalConfig);
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
        }

        $rows = $admin->select("SELECT payload_jcs FROM integration.events
            WHERE event_type = 'soc.post.ack_reminder_due' AND stream_key = ?", ['soc:post:'.$post->id], false);
        self::assertCount(3, $rows);
        $counts = [];
        foreach ($rows as $row) {
            $payload = json_decode($row->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
            $count = $payload['reminder_count'];
            $counts[] = $count;
            self::assertSame($recipient, $payload['recipient_id']);
            self::assertSame(AckReminder::sourceId($post->id, $count), $payload['source_event_id']);
            self::assertTrue($payload['is_mandatory_immediate']);
        }
        sort($counts);
        self::assertSame([1, 2, 3], $counts);
    }

    private function wire(PostgresConnection $comms, PostgresConnection $crm, ScopeContext $scope): WireReminderWakeups
    {
        $keys = new WireFixture();
        $sender = $keys->protocol('comms');
        $receiver = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central'),
            $keys, static fn (): int => WireFixture::NOW, static fn (): int => 0);
        $cache = $this->createStub(Factory::class);
        $projection = $this->createStub(Repository::class);
        $projection->method('get')->willReturn([
            'state' => 'active', 'resource_ref' => $scope->binding->resourceRef,
            'incarnation' => $scope->incarnation, 'route_revision' => '1',
        ]);
        $cache->method('store')->willReturn($projection);
        $transactions = $this->createStub(ScopedDatabasePort::class);
        $transactions->method('connection')->willReturn($crm);
        $transactions->method('scope')->willReturn($scope);
        $runtime = $this->app->make(SafeTenantRuntime::class);
        $transactions->method('run')->willReturnCallback(fn (callable $fn): mixed => $runtime->run($crm, $scope, $fn));
        $directory = $this->createStub(OrgDirectoryRepositoryPort::class);
        $directory->method('wireAuthority')->willReturn(['active' => true, 'policy_epoch' => 42, 'org_epoch' => 5]);
        $transport = $this->createMock(WireTransportInterface::class);
        $controller = new WakeupScheduleWireController($receiver,
            new WireClient($receiver, $this->createStub(WireTransportInterface::class), fn (): array => [$crm]),
            new WakeupTenantSelection($cache), new WakeupWireCommandRepository($transactions, $directory,
                new ScheduleWakeupAction(new PgWakeupRepository())));
        $transport->expects($this->exactly(3))->method('send')->willReturnCallback(
            function (WireRequest $wire, string $audience) use ($controller, $scope): WireResponse {
                self::assertSame('crm', $audience);
                $request = Request::create($wire->path, $wire->method, content: $wire->body);
                $request->headers->add($wire->headers);
                self::assertTrue($controller::matches($request));
                self::assertSame($scope->accountId, $controller->admit($request)->identity->id);
                $response = $controller($request);
                self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

                return new WireResponse($response->getStatusCode(), $response->headers->all(), $response->getContent());
            },
        );

        return new WireReminderWakeups(new FeedWireClient(
            new WireClient($sender, $transport, fn (): array => [$comms]), $sender->headers,
        ));
    }
}
