<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ExecuteWakeupAction;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ScheduleWakeupAction;
use FlexCrm\Modules\Tasks\Domain\Wakeup\StaleWakeupLease;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PgWakeupRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PublishWakeupDueHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupClaimer;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupWireCommandRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\WakeupTenantSelection;
use FlexCrm\Modules\Tasks\Presentation\Wire\WakeupScheduleWireController;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/WakeupAndSavedViewsPostgresTestCase.php';
require_once dirname(__DIR__, 5).'/packages/wire/tests/Support/WireFixture.php';

#[Group('WakeupAndSavedViews')]
final class WakeupCheckConstraintAll36TypesTest extends WakeupAndSavedViewsPostgresTestCase
{
    public function testAll36TypesCanBeScheduledAndCancelled(): void
    {
        $repository = new PgWakeupRepository();
        self::assertCount(36, WakeupTypeRegistry::cases());
        $this->tenantTx($this->runtime, function ($db) use ($repository): void {
            foreach (WakeupTypeRegistry::cases() as $type) {
                $job = $this->job($type, $type->value);
                $id = $repository->schedule($db, $this->company, $job);
                self::assertSame($id, $repository->cancel($db, $this->company, $type, $job->dedupeKey));
            }
        });
    }

    public function testUnknownTypeFailsTheCheckConstraint(): void
    {
        $this->assertSqlState('23514', fn () => $this->tenantTx($this->runtime,
            fn ($db) => $db->insert($this->rawInsert(), [$this->company, 'unknown.job', $this->actor])));
    }

    public function testWorkerLacksDirectMutationGrants(): void
    {
        $this->assertSqlState('42501', fn () => $this->tenantTx($this->worker,
            fn ($db) => $db->insert($this->rawInsert(), [$this->company, 'soc.ack_reminder', $this->actor])));
        foreach (['UPDATE tasks.sys_wakeups SET status = status WHERE false', 'DELETE FROM tasks.sys_wakeups WHERE false'] as $sql) {
            $this->assertSqlState('42501', fn () => $this->tenantTx($this->worker, fn ($db) => $db->statement($sql)));
        }
    }

    public function testSignedScheduleReplaysAndDeliversOnlyWithCompletion(): void
    {
        $fixture = new WireFixture();
        $sender = $fixture->protocol('comms');
        $recipient = new WireProtocol(new WireHeaderConfig('FlexCrm', 'crm', ['central', 'crm', 'files', 'messenger', 'feed', 'ai'], 'central', signatureSuffix: 'Context-Sig'),
            $fixture, static fn (): int => WireFixture::NOW, static fn (): int => 0);
        $cache = $this->createStub(Factory::class);
        $projection = $this->createStub(Repository::class);
        $projection->method('get')->willReturn([
            'state' => 'active', 'resource_ref' => 'pg:fixture', 'incarnation' => $this->incarnation, 'route_revision' => '1',
        ]);
        $cache->method('store')->willReturn($projection);
        $transactions = $this->createStub(ScopedDatabasePort::class);
        $transactions->method('connection')->willReturn($this->runtime);
        $transactions->method('scope')->willReturn($this->scope());
        $transactions->method('run')->willReturnCallback(fn (callable $fn): mixed => $this->tenantTx($this->runtime, $fn));
        $directory = $this->createStub(OrgDirectoryRepository::class);
        $directory->method('wireAuthority')->willReturn(['active' => true, 'policy_epoch' => 42, 'org_epoch' => 5]);
        $controller = new WakeupScheduleWireController($recipient,
            new WireClient($recipient, $this->createStub(WireTransportInterface::class), fn (): array => [$this->runtime]),
            new WakeupTenantSelection($cache), new WakeupWireCommandRepository($transactions, $directory,
                new ScheduleWakeupAction(new PgWakeupRepository())));
        $operation = new WireOperation($controller::OPERATION, 'POST', $controller::PATH);
        $context = WireContext::fromClaims(array_replace(WireFixture::claims(), [
            'issuer_cell' => 'comms', 'account_id' => $this->account, 'incarnation' => $this->incarnation,
            'company_id' => $this->company, 'actor_id' => $this->actor, 'active_role_id' => $this->roleId, 'active_role_slug' => 'owner',
        ]), $sender->headers);
        $job = $this->job(WakeupTypeRegistry::AckReminder, 'wire');
        $signed = $sender->request($operation, $context, UuidV7::generate(), 'schedule:'.$this->company,
            json_encode([
                'wakeup_type' => $job->type->value, 'dedupe_key' => $job->dedupeKey, 'entity_type' => $job->entityType,
                'entity_id' => $job->entityId, 'due_at' => $job->dueAt->format(DATE_ATOM), 'payload_json' => $job->payload,
            ], JSON_THROW_ON_ERROR), 500, WireFixture::TRACE);
        $request = Request::create($controller::PATH, 'POST', content: $signed->body);
        $request->headers->add($signed->headers);
        self::assertTrue($controller::matches($request));
        self::assertSame($this->account, $controller->admit($request)->identity->id);

        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $response = $controller($request);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
            $receipt = $sender->verifyResponse($signed, 'crm',
                new WireResponse($response->getStatusCode(), $response->headers->all(), $response->getContent()));
            self::assertSame($i > 0, $receipt->replayed);
            $ids[] = $receipt->result->data->wakeup_id;
        }
        self::assertSame($ids[0], $ids[1]);

        $leases = new WakeupClaimer();
        $claimed = $this->tenantTx($this->worker, fn ($db) =>
            $leases->claim($db, 'ack-worker', [WakeupTypeRegistry::AckReminder], 100, 60));
        $matches = array_values(array_filter($claimed, fn ($lease): bool => $lease->id === $ids[0]));
        self::assertCount(1, $matches);
        $lease = $matches[0];
        $publish = new PublishWakeupDueHandler();
        try {
            $this->tenantTx($this->worker, function ($db) use ($lease, $publish): void {
                self::assertSame('done', $publish->handle($db, $this->scope(), $lease)->value);

                throw new StaleWakeupLease();
            });
            self::fail('Expected a rolled-back publication.');
        } catch (StaleWakeupLease) {
            self::assertSame(0, $this->eventCount($lease->id));
        }
        $this->tenantTx($this->worker, fn ($db) => (new ExecuteWakeupAction($leases))->execute($db, $this->scope(), $lease, $publish));
        self::assertSame(1, $this->eventCount($lease->id));
        self::assertSame('done', $this->tenantTx($this->runtime,
            fn ($db) => $db->scalar('SELECT status FROM tasks.sys_wakeups WHERE id = ?', [$lease->id], false)));
    }

    private function eventCount(string $id): int
    {
        return (int) $this->admin->scalar("SELECT count(*) FROM integration.events WHERE event_id = ? AND event_type = 'tasks.wakeup.due'",
            [$id], false);
    }

    private function rawInsert(): string
    {
        return "INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at)
            VALUES (?, ?, 'raw', 'soc.post', ?, clock_timestamp(), clock_timestamp())";
    }
}
