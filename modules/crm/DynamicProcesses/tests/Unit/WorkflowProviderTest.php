<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Tests\Unit;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services\WorkflowWakeupHandler;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories\PgWorkflowRepository;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\DynamicProcessesServiceProvider;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

final class WorkflowProviderTest extends TestCase
{
    public function testCrmBootstrapRegistersAndMountsWorkflowRoutes(): void
    {
        $root = dirname(__DIR__, 5);
        $providers = require $root.'/apps/crm/bootstrap/providers.php';
        self::assertContains(DynamicProcessesServiceProvider::class, $providers);
        $app = new Application($root.'/apps/crm');
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        $app->instance('files', new Filesystem());
        $prior = Facade::getFacadeApplication();
        Facade::setFacadeApplication($app);
        try {
            $provider = new DynamicProcessesServiceProvider($app);
            $provider->register();
            $provider->boot(new TenantSqlGuard());
            self::assertInstanceOf(PgWorkflowRepository::class, $app->make(WorkflowRepository::class));
            $id = '10000000-0000-7000-8000-000000000001';
            foreach ([
                'POST /definitions/'.$id.'/publish' => 'publish',
                'POST /templates/'.$id.'/install' => 'install',
                'POST /approvals/'.$id.'/reject' => 'decide',
                'POST /approvals/'.$id.'/delegate' => 'delegate',
                'GET /incidents' => 'incidents',
            ] as $route => $action) {
                [$method, $path] = explode(' ', $route, 2);
                $matched = $router->getRoutes()->match(Request::create('/api/v1/processes'.$path, $method));
                self::assertStringEndsWith('@'.$action, $matched->getActionName());
            }
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($prior);
        }
    }

    public function testAllWorkflowWakeupTypesHaveDistinctBindings(): void
    {
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        (new DynamicProcessesServiceProvider($app))->register();
        $handlers = iterator_to_array($app->tagged('crm.processes.wakeup_handlers'), false);
        $types = array_map(static fn (WorkflowWakeupHandler $handler): string => $handler->type()->value, $handlers);
        self::assertSame([
            'wfl.approval_sla', 'wfl.approval_escalate', 'wfl.incident_retry',
            'wfl.timer_fire', 'wfl.deactivated_reroute', 'wfl.step_resume',
        ], $types);
    }
}
