<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use Closure;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\RuntimeServiceProvider;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Http\ContextRequestBoundary;
use Throwable;

/**
 * Mandatory regression suite for Bug #8:
 * - Outer middleware wrapping ContextRequestBoundaryMiddleware receives the real controller HTTP status (201) and JSON body.
 * - Tenancy & fence exceptions render strictly as RFC 9457 application/problem+json with full problem members.
 * - Unmanaged StreamedResponse inside the tenant frame is rejected with RFC 9457 500 streaming_response_requires_detached_transfer.
 */
final class ContextRequestBoundaryMiddlewarePipelineTest extends TestCase
{
    public function testOuterMiddlewareSeesReal201StatusAndBodyFromSynchronousPipeline(): void
    {
        $middleware = $this->makeMiddleware();

        $outerObservedStatus = null;
        $outerObservedBody = null;

        $outerMiddleware = static function (Request $request, Closure $inner) use (&$outerObservedStatus, &$outerObservedBody): Response {
            $response = $inner($request);
            $outerObservedStatus = $response->getStatusCode();
            $outerObservedBody = $response->getContent();
            $response->headers->set('X-Outer-Cors', 'allow');

            return $response;
        };

        $request = Request::create('/api/v1/items', 'POST');
        $response = $outerMiddleware($request, static fn (Request $req): Response => $middleware->handle(
            $req,
            static fn (): Response => new JsonResponse(['id' => 'item-1', 'created' => true], 201),
        ));

        self::assertSame(201, $outerObservedStatus);
        self::assertSame('{"id":"item-1","created":true}', $outerObservedBody);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('allow', $response->headers->get('X-Outer-Cors'));
        self::assertSame(['id' => 'item-1', 'created' => true], json_decode((string) $response->getContent(), true));
    }

    public function testHealthGetAndHeadBypassTenantSelectionWhilePostDoesNot(): void
    {
        $selectCalled = 0;
        $middleware = $this->makeMiddleware(static function () use (&$selectCalled): Selection {
            $selectCalled++;
            throw new ScopeRequired();
        });

        foreach ([['GET', '/up'], ['HEAD', '/up'], ['GET', '/ready'], ['HEAD', '/ready']] as [$method, $uri]) {
            $res = $middleware->handle(Request::create($uri, $method), static fn (): Response => new Response('ok', 200));
            self::assertSame(200, $res->getStatusCode());
        }
        self::assertSame(0, $selectCalled);

        $postUp = $middleware->handle(Request::create('/up', 'POST'), static fn (): Response => new Response('ok', 200));
        self::assertSame(403, $postUp->getStatusCode());
        self::assertSame(1, $selectCalled);
    }

    /**
     * @return iterable<string, array{Closure(): Throwable, int, string, bool}>
     */
    public static function tenancyFailures(): iterable
    {
        yield 'ContextDenied -> 403' => [
            static fn (): Throwable => new ContextDenied(),
            403,
            'tenant_context_denied',
            false,
        ];
        yield 'ScopeRequired -> 403' => [
            static fn (): Throwable => new ScopeRequired(),
            403,
            'tenant_context_denied',
            false,
        ];
        yield 'BindingMismatch -> 503' => [
            static fn (): Throwable => new BindingMismatch(),
            503,
            'tenant_binding_unavailable',
            true,
        ];
        yield 'StaleIncarnation -> 503' => [
            static fn (): Throwable => new StaleIncarnation(),
            503,
            'tenant_binding_unavailable',
            true,
        ];
        yield 'StaleRoute -> 503' => [
            static fn (): Throwable => new StaleRoute(),
            503,
            'tenant_binding_unavailable',
            true,
        ];
        yield 'ContextUnavailable -> 503' => [
            static fn (): Throwable => new ContextUnavailable(),
            503,
            'tenant_binding_unavailable',
            true,
        ];
        yield 'RecoveryGenerationFence -> 503' => [
            static function (): Throwable {
                try {
                    RecoveryGenerationFence::reject();
                } catch (RecoveryGenerationFence $fence) {
                    return $fence;
                }
            },
            503,
            'fenced_recovery_generation',
            true,
        ];
    }

    #[DataProvider('tenancyFailures')]
    public function testTenancyAndFenceExceptionsRenderRfc9457ProblemJson(
        Closure $makeFailure,
        int $expectedStatus,
        string $expectedCode,
        bool $expectedRetryable,
    ): void {
        $middleware = $this->makeMiddleware(static function () use ($makeFailure): never {
            throw $makeFailure();
        });

        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $request = Request::create('/api/v1/items', 'GET');
        $request->headers->set('Traceparent', "00-{$traceId}-00f067aa0ba902b7-01");

        $response = $middleware->handle($request, static fn (): Response => new Response('unreachable'));

        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('urn:app:error:'.$expectedCode, $body['type']);
        self::assertIsString($body['title']);
        self::assertNotSame('', $body['title']);
        self::assertSame($expectedStatus, $body['status']);
        self::assertIsString($body['detail']);
        self::assertNotSame('', $body['detail']);
        self::assertSame($expectedCode, $body['error_code']);
        self::assertSame($expectedRetryable, $body['retryable']);
        self::assertSame($traceId, $body['trace_id']);
    }

    public function testRecoveryGenerationFenceRenderDelegatesToRfc9457ProblemHelper(): void
    {
        try {
            RecoveryGenerationFence::assertMatches(str_repeat('a', 32), str_repeat('b', 32));
            self::fail('Expected RecoveryGenerationFence.');
        } catch (RecoveryGenerationFence $fence) {
            $response = $fence->render();
            self::assertSame(503, $response->getStatusCode());
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
            $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('urn:app:error:fenced_recovery_generation', $body['type']);
            self::assertSame('fenced_recovery_generation', $body['error_code']);
            self::assertTrue($body['retryable']);
            self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $body['trace_id']);

            // Verify Laravel's $e->render($request) contract passes Request as FIRST parameter without coercing headers/cookies into type.
            $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
            $request = Request::create('/api/v1/items', 'GET', [], ['session' => 'secret-cookie']);
            $request->headers->set('Traceparent', "00-{$traceId}-00f067aa0ba902b7-01");
            $request->headers->set('Authorization', 'Bearer secret-token');

            $withRequest = $fence->render($request);
            self::assertSame(503, $withRequest->getStatusCode());
            self::assertSame('application/problem+json', $withRequest->headers->get('Content-Type'));
            $withRequestBody = json_decode((string) $withRequest->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('urn:app:error:fenced_recovery_generation', $withRequestBody['type']);
            self::assertStringNotContainsString('secret-cookie', $withRequestBody['type']);
            self::assertStringNotContainsString('secret-token', $withRequestBody['type']);
            self::assertSame($traceId, $withRequestBody['trace_id']);
        }
    }

    #[DataProvider('tenancyFailures')]
    public function testControllerThrownTenancyAndFenceExceptionsRenderRfc9457ViaLaravelHandlerAndPipeline(
        Closure $makeFailure,
        int $expectedStatus,
        string $expectedCode,
        bool $expectedRetryable,
    ): void {
        $app = new Application();
        $config = new \Illuminate\Config\Repository([
            'runtime' => ['service_id' => 'test-cell'],
            'queue' => [
                'connections' => [
                    'database' => ['after_commit' => false],
                    'sync' => ['after_commit' => false],
                ],
                'failed' => ['database' => 'central'],
            ],
            'tenant' => ['central_cache_stores' => ['central']],
        ]);
        $app->instance('config', $config);
        $app->instance(\Illuminate\Contracts\Config\Repository::class, $config);
        $events = new \Illuminate\Events\Dispatcher($app);
        $app->instance('events', $events);
        $app->instance(\Illuminate\Contracts\Events\Dispatcher::class, $events);
        $db = $this->createStub(\Illuminate\Database\DatabaseManager::class);
        $db->method('getConnections')->willReturn([]);
        $app->instance(\Illuminate\Database\DatabaseManager::class, $db);
        $logger = new \Psr\Log\NullLogger();
        $app->instance('log', $logger);
        $app->instance(\Psr\Log\LoggerInterface::class, $logger);
        $app->singleton(ExceptionHandler::class, static fn (Application $c): Handler => new Handler($c));

        $provider = new RuntimeServiceProvider($app);
        $provider->register();
        $provider->boot(
            $app->make(\FlexChassis\Runtime\TenantQueueRegistrar::class),
            $app->make(\FlexChassis\Runtime\SqlGuardChain::class),
            $events,
            $db,
        );

        $middleware = $this->makeMiddleware();
        $traceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $request = Request::create('/api/v1/items', 'GET');
        $request->headers->set('Traceparent', "00-{$traceId}-00f067aa0ba902b7-01");

        // Simulate Laravel's Routing\Pipeline catching a controller exception and delegating to ExceptionHandler.
        $response = $middleware->handle(
            $request,
            static fn (Request $req): Response => (new Pipeline($app))
                ->send($req)
                ->then(static function () use ($makeFailure): never {
                    throw $makeFailure();
                }),
        );

        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame('urn:app:error:'.$expectedCode, $body['type']);
        self::assertSame($expectedStatus, $body['status']);
        self::assertSame($expectedCode, $body['error_code']);
        self::assertSame($expectedRetryable, $body['retryable']);
        self::assertSame($traceId, $body['trace_id']);
    }

    public function testBareStreamedResponseInsideTenantFrameReturnsRfc9457DetachedTransferError(): void
    {
        $middleware = $this->makeMiddleware();
        $request = Request::create('/api/v1/files/download', 'GET');

        $response = $middleware->handle(
            $request,
            static fn (): Response => new StreamedResponse(static function (): void {
                echo 'stream';
            }),
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('urn:app:error:streaming_response_requires_detached_transfer', $body['type']);
        self::assertSame('streaming_response_requires_detached_transfer', $body['error_code']);
        self::assertSame(500, $body['status']);
        self::assertFalse($body['retryable']);
    }

    public function testRuntimePoisonedIsRethrownAndNeverMaskedAsStreamingError(): void
    {
        $middleware = $this->makeMiddleware();
        $this->expectException(RuntimePoisoned::class);
        $middleware->handle(
            Request::create('/api/v1/items', 'GET'),
            static fn (): never => throw new RuntimePoisoned(),
        );
    }

    /**
     * @param (Closure(Request): Selection)|null $select
     */
    private function makeMiddleware(?Closure $select = null): ContextRequestBoundaryMiddleware
    {
        $runtime = new class implements TenantRuntime {
            private ContextState $state;

            public function __construct()
            {
                $this->state = ContextState::central();
            }

            public function current(): ContextState
            {
                return $this->state;
            }

            public function enter(Selection $selection, Purpose $purpose): FrameToken
            {
                throw new \LogicException('Unused in HTTP boundary test.');
            }

            public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
            {
                $previous = $this->state;
                $binding = $selection->expectedBinding ?? new BindingExpectation('pg:acc-1', '0194f3a0-0001-7000-8000-000000000001', '1');
                $identity = $selection->identity ?? new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001');
                $this->state = ContextState::active(new IsolationContext(
                    IsolationMode::Tenant,
                    $identity,
                    $selection->expectedProfile,
                    $binding,
                    $selection->extensions,
                ));
                try {
                    return $callback();
                } finally {
                    $this->state = $previous;
                }
            }

            public function restore(FrameToken $token): void {}
        };

        $defaultSelection = Selection::tenant(
            new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001'),
            new ProfileRef('tenant', 1),
            [],
            new BindingExpectation('pg:acc-1', '0194f3a0-0001-7000-8000-000000000001', '1'),
        );

        $boundary = new ContextRequestBoundary(
            $runtime,
            new Container(),
            $select ?? static fn (): Selection => $defaultSelection,
        );

        return new ContextRequestBoundaryMiddleware($boundary);
    }
}
