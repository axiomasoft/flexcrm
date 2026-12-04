<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Unit;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\DynamicPermissionRegistrar;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\SmartProcesses\Contracts\SmartProcessRegistry;
use FlexCrm\Modules\SmartProcesses\Contracts\VerticalSmartProcessRegistry;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblems;
use FlexCrm\Modules\SmartProcesses\Infrastructure\Providers\SmartProcessesServiceProvider;
use FlexCrm\Modules\SmartProcesses\Presentation\Api\SmartProcessRecordController;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\TestCase;

final class SmartProcessRouterTest extends TestCase
{
    private Application $app;
    private const string BASE = '/api/v1/smart-processes';

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__, 5).'/apps/crm');
        (new SmartProcessesServiceProvider($this->app))->register();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        Route::prefix('api')->group($this->app->basePath('routes/api.php'));
        foreach ($this->app->make(Router::class)->getRoutes() as $route) {
            $route->withoutMiddleware(['throttle:api-read', 'throttle:api-write']);
        }
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }

    public function testEntityControllerResolvesItsRegistryAndPreservesQuotaError(): void
    {
        $port = $this->createMock(SmartProcessRegistry::class);
        $port->expects(self::once())->method('create')->with(['slug' => 'test', 'name' => 'Test'])
            ->willThrowException(SmartProcessesProblems::fromCode('quota_exceeded', 402));
        $this->app->instance(SmartProcessRegistry::class, $port);
        $request = Request::create(self::BASE.'/entities', 'POST', content: '{"slug":"test","name":"Test"}');
        $this->app->instance('request', $request);
        $response = $this->app->make(Router::class)->dispatch($request);
        self::assertSame(402, $response->getStatusCode());
        self::assertSame('smart_process.quota_exceeded', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
    }

    public function testStageRouteUsesTheRecordController(): void
    {
        $route = $this->app->make(Router::class)->getRoutes()->match(Request::create(
            self::BASE.'/ticket/records/018f0000-0000-7000-8000-000000000001/stage', 'POST',
        ));
        self::assertSame(SmartProcessRecordController::class.'@move', $route->getActionName());
        self::assertSame('ticket', $route->parameter('slug'));
    }

    public function testProviderResolvesVerticalBlueprintRegistry(): void
    {
        foreach ([ScopedDatabasePort::class, AccessPipeline::class, FieldPolicyEnforcer::class,
            DynamicPermissionRegistrar::class, TariffGatePort::class, \FlexCrm\Modules\Workflows\Contracts\FieldPathReader::class] as $port) {
            $this->app->instance($port, $this->createStub($port));
        }
        self::assertInstanceOf(VerticalSmartProcessRegistry::class, $this->app->make(VerticalSmartProcessRegistry::class));
    }
}
