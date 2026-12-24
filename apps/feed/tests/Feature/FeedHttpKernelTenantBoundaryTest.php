<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Feed;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\Http\CellBootstrap;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexCrm\Feed\FeedAdmission;
use FlexCrm\Modules\Feed\Application\Ports\FeedReadAdmission;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use PHPUnit\Framework\TestCase;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;
use Tenant\Laravel\Http\ContextRequestBoundary;

final class FeedHttpKernelTenantBoundaryTest extends TestCase
{
    private ?Container $previousContainer = null;
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        foreach ([
            'APP_ENV', 'CHASSIS_UNIT_TEST', 'DB_USERNAME', 'FLEXCRM_TEST_RUN_ID', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS',
            'AUDIT_ACCOUNT_ID', 'AUDIT_TENANT_INCARNATION', 'AUDIT_TENANT_RESOURCE_REF', 'AUDIT_TENANT_RECOVERY_GENERATION',
        ] as $var) {
            $this->savedEnv[$var] = getenv($var);
        }
    }

    protected function tearDown(): void
    {
        \Illuminate\Foundation\Bootstrap\HandleExceptions::flushState($this);
        foreach ($this->savedEnv as $var => $value) {
            putenv($value === false ? $var : $var.'='.$value);
        }
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testHttpKernelBootsBindsContextBoundaryRejectsWrongAccountAndCleansContext(): void
    {
        $accountId = UuidV7::generate();
        $incarnation = UuidV7::generate();
        $resourceRef = 'account:'.$accountId;
        $recoveryGen = '1';

        putenv('APP_ENV=testing');
        putenv('CHASSIS_UNIT_TEST=0');
        putenv('DB_USERNAME=feed_runtime');
        putenv('FLEXCRM_TEST_RUN_ID=f1e2d3c4');
        putenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1,localhost');
        putenv('AUDIT_ACCOUNT_ID='.$accountId);
        putenv('AUDIT_TENANT_INCARNATION='.$incarnation);
        putenv('AUDIT_TENANT_RESOURCE_REF='.$resourceRef);
        putenv('AUDIT_TENANT_RECOVERY_GENERATION='.$recoveryGen);

        /** @var Application $app */
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        /** @var LaravelKernel $kernel */
        $kernel = $app->make(HttpKernelContract::class);
        $kernel->bootstrap();

        self::assertTrue($app->bound(ContextRequestBoundary::class));
        self::assertTrue($app->bound(TenantRuntime::class));
        self::assertTrue($kernel->hasMiddleware(CellBootstrap::class));
        self::assertTrue($kernel->hasMiddleware(FeedAdmission::class));
        self::assertTrue($kernel->hasMiddleware(CellHttpTenantAdmission::class));
        $middleware = $kernel->getGlobalMiddleware();
        self::assertLessThan(array_search(CellHttpTenantAdmission::class, $middleware, true),
            array_search(FeedAdmission::class, $middleware, true));
        self::assertTrue($kernel->hasMiddleware(ContextRequestBoundaryMiddleware::class));

        $runtime = $app->make(TenantRuntime::class);
        $calls = 0;
        $app->make(Router::class)->get('/api/v1/feed/_boundary_probe', static function () use ($runtime, &$calls): JsonResponse {
            $calls++;
            $state = $runtime->current();

            return new JsonResponse([
                'kind' => $state->kind,
                'account' => $state->context?->identity->id,
                'incarnation' => $state->context?->binding->incarnation,
            ], 200);
        });

        self::assertSame(200, $kernel->handle(Request::create('/up', 'GET'))->getStatusCode());
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 1. Valid tenant request activates runtime frame and resets on completion.
        $okReq = Request::create('/api/v1/feed/_boundary_probe', 'GET');
        $okReq->attributes->set(FeedAccess::class, $this->access($accountId, $incarnation, $resourceRef, $recoveryGen));
        $okRes = $kernel->handle($okReq);
        self::assertSame(200, $okRes->getStatusCode());
        self::assertSame([
            'kind' => 'active',
            'account' => $accountId,
            'incarnation' => $incarnation,
        ], json_decode((string) $okRes->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        self::assertNull($okReq->attributes->get(CellHttpTenantAdmission::SELECTION_ATTRIBUTE));

        foreach ([null, '2'] as $generation) {
            $incomplete = Request::create('/api/v1/feed/_boundary_probe', 'GET');
            $incomplete->attributes->set(FeedAccess::class, $this->access($accountId, $incarnation, $resourceRef, $generation));
            self::assertSame($generation === null ? 403 : 503, $kernel->handle($incomplete)->getStatusCode());
            self::assertSame(1, $calls);
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        }

        // 2. Wrong account fails closed with 403 BEFORE reaching route.
        $wrongAccount = UuidV7::generate();
        $badReq = Request::create('/api/v1/feed/_boundary_probe', 'GET');
        $badReq->attributes->set(FeedAccess::class, $this->access($wrongAccount, $incarnation, 'account:'.$wrongAccount, $recoveryGen));
        $badRes = $kernel->handle($badReq);
        self::assertSame(403, $badRes->getStatusCode());
        self::assertSame(1, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 3. Unauthenticated request fails closed with 403 BEFORE reaching route.
        $unauthRes = $kernel->handle(Request::create('/api/v1/feed/_boundary_probe', 'GET'));
        self::assertSame(403, $unauthRes->getStatusCode());
        self::assertSame(1, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        $invalid = Request::create('/api/v1/feed/posts', 'GET', server: [
            'HTTP_AUTHORIZATION' => 'Bearer invalid token',
            'HTTP_FLEXCRM_COMPANY_ID' => UuidV7::generate(),
            'HTTP_FLEXCRM_ACTIVE_ROLE' => UuidV7::generate(),
        ]);
        self::assertSame(403, $kernel->handle($invalid)->getStatusCode());
        self::assertFalse($app->bound(FeedReadAdmission::class));
        self::assertFalse($invalid->attributes->has(FeedAccess::class));
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);

        // 4. Subsequent valid request still succeeds cleanly.
        $nextReq = Request::create('/api/v1/feed/_boundary_probe', 'GET');
        $nextReq->attributes->set(FeedAccess::class, $this->access($accountId, $incarnation, $resourceRef, $recoveryGen));
        $nextRes = $kernel->handle($nextReq);
        self::assertSame(200, $nextRes->getStatusCode());
        self::assertSame(2, $calls);
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    private function access(string $accountId, string $incarnation, string $resourceRef, ?string $recoveryGen): FeedAccess
    {
        $companyId = UuidV7::generate();

        return new FeedAccess(
            new ScopeContext(
                'flexcrm',
                $accountId,
                $incarnation,
                $companyId,
                ScopeMode::Scoped,
                [$companyId],
                UuidV7::generate(),
                UuidV7::generate(),
                SchemaSearchPath::from(['feed', 'audit', 'integration', 'ext', 'pg_temp']),
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation($resourceRef, $incarnation, $recoveryGen),
            ),
            ['feed.posts.read'],
        );
    }
}
