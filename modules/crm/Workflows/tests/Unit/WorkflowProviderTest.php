<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Tests\Unit;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Workflows\Application\Runtime\WorkflowRepository;
use FlexCrm\Modules\Workflows\Application\Wakeups\Services\WorkflowWakeupHandler;
use FlexCrm\Modules\Workflows\Infrastructure\Persistence\Repositories\PgWorkflowRepository;
use FlexCrm\Modules\Workflows\Infrastructure\Providers\WorkflowsServiceProvider;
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
        self::assertContains(WorkflowsServiceProvider::class, $providers);
        $app = new Application($root.'/apps/crm');
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        $app->instance('files', new Filesystem());
        $prior = Facade::getFacadeApplication();
        Facade::setFacadeApplication($app);
        try {
            $provider = new WorkflowsServiceProvider($app);
            $provider->register();
            $provider->boot(new TenantSqlGuard());
            self::assertInstanceOf(PgWorkflowRepository::class, $app->make(WorkflowRepository::class));
            $id = '10000000-0000-7000-8000-000000000001';
            foreach ([
                'POST /definitions/'.$id.'/publish' => 'workflows.definition.publish',
                'POST /templates/'.$id.'/install' => 'workflows.template.install',
                'POST /approvals/'.$id.'/reject' => 'workflows.approval.decide',
                'POST /approvals/'.$id.'/delegate' => 'workflows.approval.delegate',
                'GET /incidents' => 'workflows.incident.list',
            ] as $route => $routeName) {
                [$method, $path] = explode(' ', $route, 2);
                $matched = $router->getRoutes()->match(Request::create('/api/v1/processes'.$path, $method));
                self::assertSame($routeName, $matched->getName());
            }
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($prior);
        }
    }

    public function testAllWorkflowWakeupTypesHaveDistinctBindings(): void
    {
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        (new WorkflowsServiceProvider($app))->register();
        $handlers = iterator_to_array($app->tagged('crm.processes.wakeup_handlers'), false);
        $types = array_map(static fn (WorkflowWakeupHandler $handler): string => $handler->type()->value, $handlers);
        self::assertSame([
            'wfl.approval_sla', 'wfl.approval_escalate', 'wfl.incident_retry',
            'wfl.timer_fire', 'wfl.deactivated_reroute', 'wfl.step_resume',
        ], $types);
    }
}
