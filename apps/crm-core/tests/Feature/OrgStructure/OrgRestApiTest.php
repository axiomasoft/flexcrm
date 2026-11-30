<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\OrgStructure;

use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgProblem;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Resources\OrgResource;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class OrgRestApiTest extends TestCase
{
    public function test_route_catalog_covers_rest_and_wire_without_registration(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $container->instance('router', $router);
        $previous = Facade::getFacadeApplication();
        Facade::clearResolvedInstance('router');
        Facade::setFacadeApplication($container);
        try {
            require dirname(__DIR__, 3).'/routes/api_org.php';
            require dirname(__DIR__, 3).'/routes/wire_org.php';

            $routes = $router->getRoutes()->getRoutes();
            self::assertCount(31, $routes);
            foreach ($routes as $route) {
                self::assertDoesNotMatchRegularExpression('#(^|/)register($|/)#i', $route->uri());
            }
            self::assertSame('org.companies.tree', $router->getRoutes()->match(Request::create('/api/v1/org/companies/tree'))->getName());
            self::assertSame('org.tokens.destroy', $router->getRoutes()->match(Request::create('/api/v1/auth/tokens/abc', 'DELETE'))->getName());
            self::assertSame('crm-core.org.get_company_tree', $router->getRoutes()->match(Request::create('/internal/v1/org/get-company-tree', 'POST'))->getName());
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($previous);
        }
    }

    public function test_projection_uses_only_declared_fields(): void
    {
        $source = ['id' => 'abc', 'full_name' => 'Alice', 'status' => 'active', 'salary' => '500', 'email' => 'alice@example.test'];
        $result = (new OrgResource($source, OrgResource::USER))->toArray(Request::create('/'));

        self::assertSame(['id' => 'abc', 'full_name' => 'Alice', 'status' => 'active'], $result);
    }

    public function test_command_rejects_duplicate_keys_before_framework_input_coercion(): void
    {
        $request = Request::create('/', 'PATCH', content: '{"name":"one","n\u0061me":"two"}');
        try {
            OrgRequest::body($request);
            self::fail('Duplicate key accepted.');
        } catch (OrgProblem $problem) {
            self::assertSame(400, $problem->status);
            self::assertSame('invalid_json', $problem->errorCode);
        }
    }

    public function test_idempotency_key_length_and_ambiguity_are_checked(): void
    {
        $request = Request::create('/', 'POST', server: ['HTTP_IDEMPOTENCY_KEY' => str_repeat('x', 96)]);
        self::assertSame(str_repeat('x', 96), OrgRequest::key($request));
        $request->headers->set('Idempotency-Key', ['one', 'two']);
        $this->expectExceptionMessage('invalid_idempotency_key');
        OrgRequest::key($request);
    }
}
