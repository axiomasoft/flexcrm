<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\ScopeAncestrySqlGuard;
use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskDeadlineRepository;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\OutboxTaskEventPublisher;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\TaskDeadlineWakeupHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksCoreServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\WakeupAndViewsServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/bootstrap.php';

#[Group('TasksCore')]
final class TasksCoreProviderTest extends TestCase
{
    public function testDueReminderUsesTheTaskEventPayloadContract(): void
    {
        $company = '018f0000-0000-7000-8000-000000000001';
        $assignee = '018f0000-0000-7000-8000-000000000002';
        $taskId = '018f0000-0000-7000-8000-000000000003';
        $wakeupId = '018f0000-0000-7000-8000-000000000004';
        $dueAt = new DateTimeImmutable('+2 hours');
        $type = WakeupTypeRegistry::DueReminder;
        $lease = new WakeupContext($wakeupId, $company, new WakeupSchedule(
            $type, 'deadline', 'tsk.task', $taskId, new DateTimeImmutable('-1 minute'),
            (object) ['task_due_at' => $dueAt->format('Y-m-d\TH:i:s.uP'), 'private' => 'scheduler only'],
        ), 'worker', '1', new DateTimeImmutable('+1 minute'), 1, 0);
        $scope = new ScopeContext('flexcrm', $company, $company, $company, ScopeMode::Scoped, [$company], null, null,
            SchemaSearchPath::from(['tasks']), scopeGucNoun: 'company');
        $tasks = $this->createStub(TaskDeadlineRepository::class);
        $tasks->method('lockTask')->willReturn(new TaskSnapshot($taskId, $company, $assignee, $assignee, 'open', false, 1, $dueAt));
        $stream = $this->createStub(TaskRepository::class);
        $stream->method('nextEventSequence')->willReturn(1);
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(1);
        $connection->expects(self::once())->method('selectOne')->willReturnCallback(
            function (string $sql, array $bindings) use ($company, $assignee, $taskId, $dueAt, $wakeupId): object {
                self::assertStringContainsString('publish_event_v1', $sql);
                self::assertSame('tsk.task.due_reminder', $bindings[3]);
                self::assertSame('{comms}', $bindings[21]);
                self::assertSame(1, $bindings[22]);
                $payload = json_decode($bindings[14], true, flags: JSON_THROW_ON_ERROR);
                $schema = json_decode(file_get_contents(dirname(__DIR__, 2).'/src/Infrastructure/Outbox/task-due-reminder.v1.schema.json'),
                    true, flags: JSON_THROW_ON_ERROR);
                self::assertEqualsCanonicalizing($schema['required'], array_keys($payload));
                foreach ($schema['properties'] as $name => $rule) {
                    self::assertIsString($payload[$name]);
                    if ($rule['format'] === 'uuid') {
                        self::assertTrue(Str::isUuid($payload[$name]));
                    }
                }
                self::assertSame($company, $payload['company_id']);
                self::assertSame($taskId, $payload['task_id']);
                self::assertSame($assignee, $payload['assignee_id']);
                self::assertSame($wakeupId, $payload['wakeup_id']);
                self::assertSame($dueAt->format('Y-m-d\TH:i:s.uP'), $payload['due_at']);

                return (object) ['created_at' => $dueAt->format('Y-m-d\TH:i:s.uP')];
            },
        );
        $events = new OutboxTaskEventPublisher($this->createStub(ScopedDatabasePort::class), $stream);
        $handler = new TaskDeadlineWakeupHandler($type, $tasks, $this->createStub(PerformanceRepository::class), $events);
        self::assertSame(WakeupOutcome::Done, $handler->handle($connection, $scope, $lease));
    }

    public function testProviderRegistersCoreWakeupsAndRoutesSoloKpiThroughTheTariffGate(): void
    {
        $priorContainer = Container::getInstance();
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        $app->instance('files', new Filesystem());
        $app->instance('middleware.disable', false);
        $request = Request::create('/api/v1/tasks/kpi/performance');
        $app->instance('request', $request);
        $database = $this->createStub(ScopedDatabasePort::class);
        $database->method('run')->willReturnCallback(static fn (callable $work) => $work());
        $database->method('scope')->willReturn(new ScopeContext(
            'flexcrm', 'account', 'incarnation', 'company', ScopeMode::Scoped, ['company'], 'actor', 'role',
            SchemaSearchPath::from(['tasks']), activeRoleSlug: 'super_admin', scopeGucNoun: 'company',
        ));
        $app->instance(ScopedDatabasePort::class, $database);
        $access = $this->createMock(AccessPipelinePort::class);
        $access->expects(self::never())->method('prepare');
        $app->instance(AccessPipelinePort::class, $access);
        $tariff = $this->createMock(TariffGatePort::class);
        $tariff->expects(self::once())->method('requireFeature')->with('account', 'tasks.recurrence_dependencies_kpi')
            ->willThrowException(new WireError('tariff_feature_disabled', 403, 'The feature is disabled.'));
        $app->instance(TariffGatePort::class, $tariff);

        $prior = Facade::getFacadeApplication();
        Facade::clearResolvedInstance('router');
        Facade::setFacadeApplication($app);
        try {
            $provider = new TasksCoreServiceProvider($app);
            $provider->register();
            $tenant = new TenantSqlGuard();
            $provider->boot($tenant, new SqlGuardChain(new ScopeAncestrySqlGuard(), new StateMachineSqlGuard(), $tenant));
            /** @var Router $router */
            $router = $app->make('router');
            $router->middlewareGroup('api', []);
            $router->aliasMiddleware('throttle', PassThroughThrottle::class);
            $response = $router->dispatch($request);
            self::assertSame(403, $response->getStatusCode());
            self::assertSame('tariff_feature_disabled', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);

            $types = [];
            foreach ($app->tagged(WakeupAndViewsServiceProvider::HANDLERS) as $handler) {
                self::assertInstanceOf(WakeupHandlerInterface::class, $handler);
                $types[] = $handler->type()->value;
            }
            self::assertSame(['tsk.due_reminder', 'tsk.overdue_escalation', 'tsk.kpi_reconcile'], $types);
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($prior);
            Container::setInstance($priorContainer);
        }
    }
}

final class PassThroughThrottle
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
