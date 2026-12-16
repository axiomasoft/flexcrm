<?php

declare(strict_types=1);

namespace FlexCrm\Apps\Central\Tests\Contract;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutOrderRepository;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutPaymentProvider;
use FlexCrm\Modules\Billing\Application\Services\CheckoutOrders;
use FlexCrm\Modules\Billing\Presentation\Http\StorefrontController;
use FlexCrm\Modules\Identity\Presentation\AuthenticateIdentity;
use FlexCrm\Modules\Identity\Presentation\IdentityHttpBoundary;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class StorefrontTest extends TestCase
{
    private function boot(): Application
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }

        return $app;
    }

    public function testGuestPricingAndBoundaries(): void
    {
        $app = $this->boot();
        $controller = $app->make(StorefrontController::class);
        $connections = $app['db']->getConnections();
        self::assertFalse($app->make(CheckoutPaymentProvider::class)->isConfigured());
        self::assertInstanceOf(CheckoutOrders::class, $app->make(CheckoutOrders::class));
        $id = UuidV7::generate();
        $routes = $app['router']->getRoutes();
        foreach (['catalog' => 'GET', 'preview' => 'POST', 'orders' => 'POST', "orders/$id" => 'GET', "orders/$id/payment" => 'POST'] as $path => $method) {
            $route = $routes->match(Request::create('/api/v1/storefront/'.$path, $method));
            $private = str_starts_with($path, 'orders');
            self::assertSame($private, in_array(AuthenticateIdentity::class, $route->middleware(), true));
            self::assertSame($private, in_array(IdentityHttpBoundary::class, $route->middleware(), true));
        }
        self::assertFalse($controller->catalog()['published']);
        $cart = $controller->preview($this->request('{"lines":[{"seats":10},{"seats":3}]}'));
        self::assertSame(1937000, $cart['net_minor']);
        self::assertSame(2363140, $cart['gross_minor']);
        self::assertFalse($cart['payment_enabled']);
        foreach (['{"lines":[{"seats":3,"seats":1}]}', '{"lines":[{"seats":2,"price":0}]}',
            '{"lines":{"0":{"seats":1}}}', '{"lines":[{"seats":1}],"owner_id":"other"}', '{"lines":[{"seats":1.5}]}'] as $invalid) {
            try {
                $controller->preview($this->request($invalid));
                self::fail('Unexpected checkout input accepted.');
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
            }
        }
        self::assertSame($connections, $app['db']->getConnections());
    }

    public function testAuthenticatedButUnverifiedBuyerCannotReadAnOrder(): void
    {
        $controller = $this->boot()->make(StorefrontController::class);
        $request = $this->request('{}');
        $actor = UuidV7::generate();
        $request->attributes->set('idp.actor', $actor);
        $user = new \Illuminate\Foundation\Auth\User();
        $user->forceFill(['id' => $actor, 'email_verified_at' => null]);
        $request->setUserResolver(static fn () => $user);
        $orders = $this->createMock(CheckoutOrderRepository::class);
        $orders->expects(self::never())->method('get');
        $this->expectException(DomainProblem::class);
        $this->expectExceptionCode(403);
        $controller->show($request, $orders, UuidV7::generate());
    }

    private function request(string $json): Request
    {
        return Request::create('/api/v1/storefront/preview', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $json);
    }
}
