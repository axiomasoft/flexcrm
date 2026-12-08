<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksEndpointCatalog;
use Illuminate\Container\Container;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('TasksCore')]
final class TaskHttpCreationTest extends TasksCorePostgresTestCase
{
    public function test_create_returns_the_committed_task_and_publishes_its_company_events(): void
    {
        [$scoped, $access, , $tasks, $performance, $events] = $this->services($this->actor);
        $previousApp = Container::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        try {
            foreach ([
                ScopedDatabasePort::class => $scoped,
                AccessPipeline::class => $access,
                TaskRepository::class => $tasks,
                TaskPerformanceProjector::class => $performance,
                TaskEventPublisher::class => $events,
                WakeupScheduler::class => $this->createStub(WakeupScheduler::class),
            ] as $contract => $instance) {
                $app->instance($contract, $instance);
            }
            $router = $app->make(Router::class);
            $router->middlewareGroup('api', []);
            $router->middlewareGroup('throttle:api-write', []);
            TasksEndpointCatalog::registerCore($router, $app);
            $request = Request::create('/api/v1/tasks/tasks', 'POST',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: json_encode(['title' => 'Review the task'], JSON_THROW_ON_ERROR),
            );
            $app->instance('request', $request);
            $response = $router->dispatch($request);
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacade);
            Container::setInstance($previousApp);
        }

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $taskId = $body['data']['id'];
        self::assertSame(['data' => ['id' => $taskId, 'version' => 1]], $body);
        $this->tenantTx($this->runtime, function (PostgresConnection $pg) use ($taskId): void {
            $task = $pg->table('tasks.tsk_tasks')->where('id', $taskId)->sole();
            self::assertSame('Review the task', $task->title);
            self::assertSame($this->actor, $task->assignee_id);
            self::assertSame(2, $task->event_sequence);
        });

        $events = $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$taskId)
            ->orderBy('stream_seq')->get();
        self::assertSame(['tsk.task.created', 'tsk.task.assigned'], $events->pluck('event_type')->all());
        self::assertSame(['company', 'company'], $events->pluck('origin_scope_type')->all());
        self::assertSame([$this->company, $this->company], $events->pluck('origin_scope_id')->all());
    }
}
