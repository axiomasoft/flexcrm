<?php

declare(strict_types=1);

namespace FlexCrm\Tests\ControlPlane;

use FlexChassis\Runtime\Http\CellBootstrap;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Tenant\Runtime\SafeTenantRuntime;

final class CentralHttpKernelContextBoundaryTest extends TestCase
{
    private ?Container $previousContainer = null;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        foreach ([
            'APP_ENV', 'APP_KEY', 'CHASSIS_UNIT_TEST', 'DB_USERNAME', 'DB_HOST', 'DB_PORT',
            'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS',
        ] as $var) {
            $this->savedEnv[$var] = getenv($var);
        }
    }

    protected function tearDown(): void
    {
        \Illuminate\Foundation\Bootstrap\HandleExceptions::flushState($this);
        foreach ($this->savedEnv as $var => $value) {
            if ($value === false) {
                putenv($var);
                unset($_ENV[$var], $_SERVER[$var]);
            } else {
                putenv($var.'='.$value);
                $_ENV[$var] = $_SERVER[$var] = $value;
            }
        }
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testHttpKernelAdmitsCentralFrameAndRejectsUnverifiedTenantSelection(): void
    {
        $this->putEnv('APP_ENV', 'testing');
        $this->putEnv('CHASSIS_UNIT_TEST', '0');
        $this->putEnv('DB_USERNAME', 'cp_runtime');
        $this->putEnv('DB_HOST', '127.0.0.1');
        $this->putEnv('DB_PORT', '1');
        $this->putEnv('APP_KEY', 'base64:'.base64_encode(random_bytes(32)));
        $this->putEnv('FLEXCRM_TEST_RUN_ID', 'c1c2d3e4');
        $this->putEnv('FLEXCRM_TEST_ALLOWED_DB_HOSTS', '127.0.0.1,localhost');

        /** @var Application $app */
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        /** @var LaravelKernel $kernel */
        $kernel = $app->make(HttpKernelContract::class);
        $kernel->bootstrap();

        self::assertTrue($app->bound(ContextRequestBoundary::class));
        self::assertTrue($app->bound(TenantRuntime::class));
        self::assertInstanceOf(SafeTenantRuntime::class, $app->make(TenantRuntime::class));
        self::assertTrue($kernel->hasMiddleware(CellBootstrap::class));
        self::assertTrue($kernel->hasMiddleware(ContextRequestBoundaryMiddleware::class));

        $runtime = $app->make(TenantRuntime::class);
        $calls = 0;
        $app->make(Router::class)->get('/api/v1/_central_boundary_probe', static function () use ($runtime, &$calls): JsonResponse {
            $calls++;

            return new JsonResponse(['kind' => $runtime->current()->kind], 200);
        });

        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        self::assertSame(200, $kernel->handle(Request::create('/up', 'GET'))->getStatusCode());
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        $ok = $kernel->handle(Request::create('/api/v1/_central_boundary_probe', 'GET'));
        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        self::assertSame(
            ['kind' => 'central'],
            json_decode((string) $ok->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(1, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        $ran = false;
        try {
            $runtime->run(
                Selection::tenant(
                    new IsolationIdentity('account', '01900000-0000-7000-8000-000000000001'),
                    new ProfileRef('central', 1),
                ),
                new Purpose('tenant:http'),
                static function () use (&$ran): string {
                    $ran = true;

                    return 'admitted';
                },
            );
            self::fail('A tenant selection without a binding proof was admitted.');
        } catch (TenantFailure) {
            self::assertFalse($ran);
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }
    }

    private function putEnv(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
}
