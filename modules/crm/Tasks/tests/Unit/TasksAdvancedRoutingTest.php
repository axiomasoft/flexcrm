<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use App\Http\Middleware\EnsureFeatureLicensed;
use Closure;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceInstancePublisher;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksAdvancedServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\WakeupAndViewsServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 5).'/apps/crm/app/Http/Middleware/EnsureFeatureLicensed.php';

#[Group('TasksAdvanced')]
final class TasksAdvancedRoutingTest extends TestCase
{
    public function testSoloTariffBlocksBothWriteEndpointsWithAnUnrestrictedPermissionProof(): void
    {
        $priorContainer = Container::getInstance();
        $priorFacade = Facade::getFacadeApplication();
        $app = new Application(dirname(__DIR__, 5).'/apps/crm');
        $app->instance('files', new Filesystem());
        $app->instance('middleware.disable', false);
        $tariff = $this->createMock(TariffGatePort::class);
        $tariff->method('withinRequest')->willReturnCallback(static fn (Closure $work) => $work($tariff));
        $tariff->expects(self::exactly(2))->method('requireFeature')->with('account', 'tasks.recurrence_dependencies_kpi', true, 1)
            ->willThrowException(new WireError('tariff_feature_disabled', 403, 'Solo feature is disabled.'));
        $app->instance(TariffGatePort::class, $tariff);

        $proof = $this->createStub(AccessProofContract::class);
        $proof->method('allows')->willReturn(true);
        $proof->method('accountId')->willReturn('account');
        $proof->method('policyEpoch')->willReturn(1);
        Facade::clearResolvedInstance('router');
        Facade::setFacadeApplication($app);
        try {
            $provider = new TasksAdvancedServiceProvider($app);
            $provider->register();
            $provider->boot(new TenantSqlGuard());
            /** @var Router $router */
            $router = $app->make('router');
            $router->middlewareGroup('api', [EnsureFeatureLicensed::class]);
            $router->aliasMiddleware('throttle', AdvancedPassThroughThrottle::class);
            foreach (['018f0000-0000-7000-8000-000000000001/dependencies', 'recurrence'] as $path) {
                $request = Request::create('/api/v1/tasks/'.$path, 'POST', content: '{}');
                $request->attributes->set(AccessProofContract::REQUEST_ATTRIBUTE, $proof);
                $app->instance('request', $request);
                $response = $router->dispatch($request);
                self::assertSame(403, $response->getStatusCode());
                self::assertSame('tariff_feature_disabled', json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error_code']);
            }
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($priorFacade);
            Container::setInstance($priorContainer);
        }
    }

    public function testProviderTagsTheRecurrenceMaterializationHandler(): void
    {
        $app = new Container();
        (new TasksAdvancedServiceProvider($app))->register();
        $app->instance(RecurrenceInstancePublisher::class, $this->createStub(RecurrenceInstancePublisher::class));
        $handlers = iterator_to_array($app->tagged(WakeupAndViewsServiceProvider::HANDLERS));
        self::assertCount(1, $handlers);
        self::assertInstanceOf(WakeupHandlerInterface::class, $handlers[0]);
        self::assertSame(WakeupTypeRegistry::RecurrenceMaterialize, $handlers[0]->type());
    }
}

final class AdvancedPassThroughThrottle
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
