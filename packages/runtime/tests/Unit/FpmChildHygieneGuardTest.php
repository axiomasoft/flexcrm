<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use Closure;
use FlexChassis\Runtime\Fpm\ChildHygienePoisonException;
use FlexChassis\Runtime\Fpm\FpmChildHygieneGuard;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Observability\OtelPiiRedactor;
use FlexChassis\Runtime\RuntimeServiceProvider;
use Illuminate\Auth\AuthManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\SessionManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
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
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Http\ContextRequestBoundary;

final class FpmChildHygieneGuardTest extends TestCase
{
    private string $tmpBase;

    private string $originalCwd;

    private int $originalUmask;

    protected function setUp(): void
    {
        parent::setUp();
        $cwd = getcwd();
        self::assertIsString($cwd);
        $this->originalCwd = $cwd;
        $this->originalUmask = umask();
        $this->tmpBase = sys_get_temp_dir().'/hygiene-guard-test-'.bin2hex(random_bytes(6));
        mkdir($this->tmpBase, 0700, true);
    }

    protected function tearDown(): void
    {
        umask($this->originalUmask);
        if (is_dir($this->originalCwd)) {
            chdir($this->originalCwd);
        }
        $this->removeDir($this->tmpBase);
        parent::tearDown();
    }

    public function testCleanRequestPassesAssertCleanExitAndRemovesOnlyOwnedTempDir(): void
    {
        $siblingDir = $this->tmpBase.'/sibling-untouched';
        mkdir($siblingDir, 0700, true);
        file_put_contents($siblingDir.'/keep.txt', 'must-survive');

        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $reqTmp = $guard->beginRequest();
        self::assertDirectoryExists($reqTmp);
        mkdir($reqTmp.'/nested', 0700, true);
        file_put_contents($reqTmp.'/nested/scratch.bin', 'ephemeral');

        // Temporarily alter cwd & umask and restore them properly before exit.
        $savedUmask = umask(0077);
        chdir($reqTmp);
        chdir($this->originalCwd);
        umask($savedUmask);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects(self::once())->method('getAttribute')->with(PDO::ATTR_PERSISTENT)->willReturn(false);

        $conn = $this->createMock(Connection::class);
        $conn->method('transactionLevel')->willReturn(0);
        $conn->expects(self::once())->method('getConfig')->with('options')->willReturn([PDO::ATTR_PERSISTENT => false]);
        $conn->method('getRawPdo')->willReturn($pdo);
        $conn->method('getRawReadPdo')->willReturn(null);

        $redis = new class {
            public function getPersistentID(): ?string
            {
                return null;
            }

            public function isPersistent(): bool
            {
                return false;
            }
        };

        $guard->assertCleanExit(
            ['tenant' => $conn],
            ['cache' => $redis, 'session' => ['persistent' => false]],
            static fn (): bool => false,
        );

        self::assertDirectoryDoesNotExist($reqTmp);
        self::assertDirectoryExists($siblingDir);
        self::assertSame('must-survive', file_get_contents($siblingDir.'/keep.txt'));
        self::assertSame($this->originalCwd, getcwd());
        self::assertSame($this->originalUmask, umask());
        self::assertTrue(FpmChildHygieneGuard::isScopedCacheKey('app:tenant:acc-1:gen:42:item'));
        self::assertFalse(FpmChildHygieneGuard::isScopedCacheKey('unscoped:item:1'));
    }

    public function testOpenRawPdoTransactionThrowsChildHygienePoisonException(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $reqTmp = $guard->beginRequest();

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('getAttribute')->with(PDO::ATTR_PERSISTENT)->willReturn(false);

        try {
            $guard->assertCleanExit(['raw' => $pdo], [], static fn (): bool => false);
            self::fail('Expected ChildHygienePoisonException for open raw PDO transaction.');
        } catch (ChildHygienePoisonException $e) {
            self::assertSame(ChildHygienePoisonException::POISON_EXIT, $e->getCode());
            self::assertStringContainsString('open transaction', strtolower($e->getMessage()));
            self::assertDirectoryDoesNotExist($reqTmp);
        }
    }

    public function testOpenLaravelTransactionThrowsChildHygienePoisonException(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $guard->beginRequest();

        $conn = $this->createMock(Connection::class);
        $conn->method('transactionLevel')->willReturn(1);
        $conn->expects(self::once())->method('getConfig')->with('options')->willReturn([]);
        $conn->method('getRawPdo')->willReturn(null);
        $conn->method('getRawReadPdo')->willReturn(null);

        $this->expectException(ChildHygienePoisonException::class);
        $this->expectExceptionMessage('transactionLevel=1');
        $guard->assertCleanExit(['tenant' => $conn], [], static fn (): bool => false);
    }

    public function testPersistentPdoAttributeThrowsChildHygienePoisonException(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $guard->beginRequest();

        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects(self::once())->method('getAttribute')->with(PDO::ATTR_PERSISTENT)->willReturn(true);

        $this->expectException(ChildHygienePoisonException::class);
        $this->expectExceptionMessage('ATTR_PERSISTENT=true');
        $guard->assertCleanExit(['tenant' => $pdo], [], static fn (): bool => false);
    }

    public function testPersistentRedisClientThrowsChildHygienePoisonException(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $guard->beginRequest();

        $persistentRedis = new class {
            public function getPersistentID(): string
            {
                return 'pconn-1';
            }
        };

        $this->expectException(ChildHygienePoisonException::class);
        $this->expectExceptionMessage('persistent connection');
        $guard->assertCleanExit([], ['default' => $persistentRedis], static fn (): bool => false);
    }

    public function testMutatedUmaskThrowsChildHygienePoisonExceptionAndRestoresBaseline(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $reqTmp = $guard->beginRequest();
        $mutated = $this->originalUmask === 0077 ? 0027 : 0077;
        umask($mutated);

        try {
            $guard->assertCleanExit([], [], static fn (): bool => false);
            self::fail('Expected ChildHygienePoisonException for mutated umask.');
        } catch (ChildHygienePoisonException $e) {
            self::assertStringContainsString('umask', strtolower($e->getMessage()));
            self::assertSame($this->originalUmask, umask(), 'Guard must restore baseline umask even when throwing.');
            self::assertDirectoryDoesNotExist($reqTmp);
        }
    }

    public function testMutatedCwdThrowsChildHygienePoisonExceptionAndRestoresBaseline(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $reqTmp = $guard->beginRequest();
        chdir($this->tmpBase);

        try {
            $guard->assertCleanExit([], [], static fn (): bool => false);
            self::fail('Expected ChildHygienePoisonException for mutated cwd.');
        } catch (ChildHygienePoisonException $e) {
            self::assertStringContainsString('cwd', strtolower($e->getMessage()));
            self::assertSame($this->originalCwd, getcwd(), 'Guard must restore baseline cwd even when throwing.');
            self::assertDirectoryDoesNotExist($reqTmp);
        }
    }

    public function testUnscopedCacheEntryThrowsChildHygienePoisonException(): void
    {
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $guard->beginRequest();

        $this->expectException(ChildHygienePoisonException::class);
        $this->expectExceptionMessage('Unscoped tenant/scope cache entry');
        $guard->assertCleanExit([], [], static fn (): bool => true);
    }

    public function testMiddlewareRoutesChildHygienePoisonExceptionToProcessBoundaryBeforeCatchAll(): void
    {
        $terminatedReason = null;
        $boundary = $this->makeContextBoundary();
        $guard = new FpmChildHygieneGuard($this->tmpBase);

        $middleware = new ContextRequestBoundaryMiddleware(
            boundary: $boundary,
            problemTypePrefix: 'urn:app:error:',
            hygieneGuard: $guard,
            hygieneSnapshotProvider: static fn (): array => [
                'connections' => [],
                'redis' => [],
                'hasUnscopedCache' => static fn (): bool => true,
            ],
            poisonTerminator: static function (ChildHygienePoisonException $failure) use (&$terminatedReason): never {
                $terminatedReason = $failure->getMessage();
                throw new RuntimeException('STOP_INTERCEPTED:'.$failure->getMessage(), ChildHygienePoisonException::POISON_EXIT);
            },
        );

        try {
            $middleware->handle(
                Request::create('/api/v1/probe', 'GET'),
                static fn (): Response => new Response('ok', 200),
            );
            self::fail('Expected poison terminator to be invoked.');
        } catch (RuntimeException $intercepted) {
            self::assertSame(ChildHygienePoisonException::POISON_EXIT, $intercepted->getCode());
            self::assertNotNull($terminatedReason);
            self::assertStringContainsString('Unscoped tenant/scope cache entry', $terminatedReason);
        }

        // Also verify post-stream terminate() hygiene poison under send() hits poisonTerminator.
        $terminatedAfterStream = null;
        $streamMiddleware = new ContextRequestBoundaryMiddleware(
            boundary: $boundary,
            problemTypePrefix: 'urn:app:error:',
            hygieneGuard: new FpmChildHygieneGuard($this->tmpBase),
            hygieneSnapshotProvider: static fn (): array => [
                'connections' => [],
                'redis' => [],
                'hasUnscopedCache' => static fn (): bool => false,
            ],
            poisonTerminator: static function (ChildHygienePoisonException $failure) use (&$terminatedAfterStream): never {
                $terminatedAfterStream = $failure->getMessage();
                throw new RuntimeException('STREAM_STOP_INTERCEPTED', ChildHygienePoisonException::POISON_EXIT);
            },
        );

        ob_start();
        try {
            $streamMiddleware->send(
                Request::create('/api/v1/stream', 'GET'),
                static fn (): Response => new StreamedResponse(static function (): void {
                    echo 'chunk-a';
                }, 200),
                static function (): void {
                    throw new ChildHygienePoisonException('Post-stream transaction leak');
                },
            );
            self::fail('Expected post-stream poison terminator to be invoked.');
        } catch (RuntimeException $intercepted) {
            self::assertSame('STREAM_STOP_INTERCEPTED', $intercepted->getMessage());
            self::assertSame('Post-stream transaction leak', $terminatedAfterStream);
        } finally {
            ob_end_clean();
        }
    }

    public function testRuntimeServiceProviderRegistersHygieneGuardAndOtelPiiRedactor(): void
    {
        $this->loadIlluminateHelpers();

        $app = new Application();
        Container::setInstance($app);
        $config = new ConfigRepository([
            'runtime' => [
                'service_id' => 'test-service',
                'fpm_request_tmp_dir' => $this->tmpBase,
                'otel_pii' => [
                    'redact_ten_digit_tax_id' => false,
                ],
            ],
        ]);
        $app->instance('config', $config);
        $app->instance(ConfigContract::class, $config);

        $provider = new RuntimeServiceProvider($app);
        $provider->register();

        $guardInstance = $app->make(FpmChildHygieneGuard::class);
        self::assertInstanceOf(FpmChildHygieneGuard::class, $guardInstance);
        $app->forgetScopedInstances();
        self::assertSame(
            $guardInstance,
            $app->make(FpmChildHygieneGuard::class),
            'FpmChildHygieneGuard must be registered as singleton so forgetScopedInstances() preserves worker baseline.',
        );
        self::assertInstanceOf(OtelPiiRedactor::class, $app->make(OtelPiiRedactor::class));
    }

    public function testResetFrameworkStateDoesNotEagerlyInstantiateUnresolvedManagersAndClearsResolvedState(): void
    {
        $this->loadIlluminateHelpers();
        $container = new Container();
        $config = new ConfigRepository([
            'auth' => [
                'defaults' => ['guard' => 'test_guard'],
                'guards' => [
                    'test_guard' => ['driver' => 'test_custom'],
                ],
            ],
            'session' => [
                'driver' => 'array',
                'lifetime' => 120,
                'cookie' => 'test_session',
                'serialization' => 'php',
            ],
        ]);
        $container->instance('config', $config);
        $container->instance(ConfigContract::class, $config);

        $authFactoryCalls = 0;
        $sessionFactoryCalls = 0;
        $scopedFactoryCalls = 0;

        $container->singleton('auth', static function (Container $c) use (&$authFactoryCalls): AuthManager {
            $authFactoryCalls++;
            $manager = new AuthManager($c);
            $manager->extend('test_custom', static fn (): Guard => FpmChildHygieneGuardTest::makeFakeGuard());

            return $manager;
        });

        $container->singleton('session', static function (Container $c) use (&$sessionFactoryCalls): SessionManager {
            $sessionFactoryCalls++;
            $manager = new SessionManager($c);
            $manager->extend('array', static fn (): ArraySessionHandler => new ArraySessionHandler(120));

            return $manager;
        });

        $container->scoped('test.scoped_state', static function () use (&$scopedFactoryCalls): stdClass {
            $scopedFactoryCalls++;
            $obj = new stdClass();
            $obj->seq = $scopedFactoryCalls;

            return $obj;
        });

        $guard = new FpmChildHygieneGuard($this->tmpBase);

        // Before auth/session are resolved, resetFrameworkState() must NOT eagerly instantiate them.
        $guard->resetFrameworkState($container);
        self::assertSame(0, $authFactoryCalls, 'resetFrameworkState must not eagerly resolve unused auth manager.');
        self::assertSame(0, $sessionFactoryCalls, 'resetFrameworkState must not eagerly resolve unused session manager.');

        // Now resolve auth, session, and scoped state, dirty them, and verify resetFrameworkState() clears all three.
        /** @var AuthManager $auth */
        $auth = $container->make('auth');
        $guardA = $auth->guard('test_guard');
        self::assertTrue($auth->hasResolvedGuards());

        /** @var SessionManager $session */
        $session = $container->make('session');
        $storeA = $session->driver('array');
        $oldId = $storeA->getId();
        $storeA->put('tenant_secret', 'alpha-secret');

        $scopedA = $container->make('test.scoped_state');

        $guard->resetFrameworkState($container);

        self::assertFalse($auth->hasResolvedGuards(), 'AuthManager guards must be cleared.');
        self::assertSame([], $storeA->all(), 'Session store attributes must be flushed.');
        self::assertNotSame($oldId, $storeA->getId(), 'Session store ID must be rotated.');
        self::assertSame([], $session->getDrivers(), 'SessionManager drivers must be cleared.');
        self::assertNotSame($guardA, $auth->guard('test_guard'));
        self::assertNotSame($scopedA, $container->make('test.scoped_state'));
        self::assertSame(2, $scopedFactoryCalls);
    }

    public function testMiddlewareResetsAuthSessionAndScopedInstancesBetweenConsecutiveRequests(): void
    {
        $this->loadIlluminateHelpers();
        foreach ([false, true] as $useSnapshotProvider) {
            $container = new Container();
            $config = new ConfigRepository([
                'auth' => [
                    'defaults' => ['guard' => 'test_guard'],
                    'guards' => [
                        'test_guard' => ['driver' => 'test_custom'],
                    ],
                ],
                'session' => [
                    'driver' => 'array',
                    'lifetime' => 120,
                    'cookie' => 'test_session',
                    'serialization' => 'php',
                ],
            ]);
            $container->instance('config', $config);
            $container->instance(ConfigContract::class, $config);

            $scopedFactoryCalls = 0;

            $container->singleton('auth', static function (Container $c): AuthManager {
                $manager = new AuthManager($c);
                $manager->extend('test_custom', static fn (): Guard => FpmChildHygieneGuardTest::makeFakeGuard());

                return $manager;
            });

            $container->singleton('session', static function (Container $c): SessionManager {
                $manager = new SessionManager($c);
                $manager->extend('array', static fn (): ArraySessionHandler => new ArraySessionHandler(120));

                return $manager;
            });

            $container->scoped('test.scoped_state', static function () use (&$scopedFactoryCalls): stdClass {
                $scopedFactoryCalls++;
                $obj = new stdClass();
                $obj->seq = $scopedFactoryCalls;
                $obj->tenant = null;

                return $obj;
            });

            $boundary = $this->makeContextBoundary($container);
            $guard = new FpmChildHygieneGuard($this->tmpBase);
            $middleware = new ContextRequestBoundaryMiddleware(
                boundary: $boundary,
                problemTypePrefix: 'urn:app:error:',
                hygieneGuard: $guard,
                hygieneSnapshotProvider: $useSnapshotProvider
                    ? static fn (): array => [
                        'connections' => [],
                        'redis' => [],
                        'hasUnscopedCache' => static fn (): bool => false,
                    ]
                    : null,
            );

            // Request 1 (Tenant A): resolve scoped service, auth guard, and session driver and write Tenant A state.
            $scopedA = null;
            $guardA = null;
            $sessionStoreA = null;
            $sessionIdA = null;
            $resA = $middleware->handle(
                Request::create('/api/v1/tenant-a', 'GET'),
                static function () use ($container, &$scopedA, &$guardA, &$sessionStoreA, &$sessionIdA): Response {
                    $scopedA = $container->make('test.scoped_state');
                    $scopedA->tenant = 'tenant-a';

                    /** @var AuthManager $auth */
                    $auth = $container->make('auth');
                    $guardA = $auth->guard('test_guard');
                    self::assertTrue($auth->hasResolvedGuards());

                    /** @var SessionManager $session */
                    $session = $container->make('session');
                    $sessionStoreA = $session->driver('array');
                    $sessionIdA = $sessionStoreA->getId();
                    $sessionStoreA->put('tenant_secret', 'alpha-secret');

                    return new Response('a-ok', 200);
                },
            );
            self::assertSame(200, $resA->getStatusCode());
            self::assertSame(1, $scopedFactoryCalls);

            /** @var AuthManager $authAfterA */
            $authAfterA = $container->make('auth');
            self::assertFalse($authAfterA->hasResolvedGuards(), 'AuthManager guards must be forgotten after request exit.');

            /** @var SessionManager $sessionAfterA */
            $sessionAfterA = $container->make('session');
            self::assertSame([], $sessionAfterA->getDrivers(), 'SessionManager drivers must be cleared after request exit.');
            self::assertNotNull($sessionStoreA);
            self::assertSame([], $sessionStoreA->all(), 'Flushed session store must contain zero Tenant A attributes.');
            self::assertNotSame($sessionIdA, $sessionStoreA->getId(), 'Session ID must be rotated on reset.');

            // Request 2 (Tenant B): scoped service, auth guard, and session driver must be completely clean.
            $scopedB = null;
            $guardB = null;
            $sessionSecretSeenByB = 'sentinel';
            $resB = $middleware->handle(
                Request::create('/api/v1/tenant-b', 'GET'),
                static function () use ($container, &$scopedB, &$guardB, &$sessionSecretSeenByB): Response {
                    $scopedB = $container->make('test.scoped_state');

                    /** @var AuthManager $auth */
                    $auth = $container->make('auth');
                    $guardB = $auth->guard('test_guard');

                    /** @var SessionManager $session */
                    $session = $container->make('session');
                    $sessionSecretSeenByB = $session->driver('array')->get('tenant_secret');

                    return new Response('b-ok', 200);
                },
            );
            self::assertSame(200, $resB->getStatusCode());
            self::assertSame(2, $scopedFactoryCalls);
            self::assertNotSame($scopedA, $scopedB, 'Scoped instance must be re-created for the next request.');
            self::assertNull($scopedB->tenant);
            self::assertNotSame($guardA, $guardB, 'Auth guard instance must not leak across requests.');
            self::assertNull($sessionSecretSeenByB, 'Session data from Tenant A must never leak to Tenant B.');
        }
    }

    public function testMiddlewareFrameworkResetFailureInvokesPoisonTerminator(): void
    {
        // Case 1: Container::forgetScopedInstances() throws inside FpmChildHygieneGuard::resetFrameworkState()
        $failingScopedContainer = new class extends Container {
            public function forgetScopedInstances(): void
            {
                throw new RuntimeException('scoped reset exploded');
            }
        };

        $terminatedFailure = null;
        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $capturedTmpDir = null;

        $middleware = new ContextRequestBoundaryMiddleware(
            boundary: $this->makeContextBoundary($failingScopedContainer),
            problemTypePrefix: 'urn:app:error:',
            hygieneGuard: $guard,
            hygieneSnapshotProvider: static fn (): array => [
                'connections' => [],
                'redis' => [],
                'hasUnscopedCache' => static fn (): bool => false,
            ],
            poisonTerminator: static function (ChildHygienePoisonException $failure) use (&$terminatedFailure): never {
                $terminatedFailure = $failure;
                throw new RuntimeException('RESET_POISON_INTERCEPTED', ChildHygienePoisonException::POISON_EXIT, $failure);
            },
        );

        try {
            $middleware->handle(
                Request::create('/api/v1/reset-fail', 'GET'),
                static function () use ($guard, &$capturedTmpDir): Response {
                    $capturedTmpDir = $guard->requestTmpDir();
                    file_put_contents($capturedTmpDir.'/scratch.txt', 'ephemeral');

                    return new Response('ok', 200);
                },
            );
            self::fail('Expected poisonTerminator to be invoked when resetFrameworkState() throws.');
        } catch (RuntimeException $intercepted) {
            self::assertSame('RESET_POISON_INTERCEPTED', $intercepted->getMessage());
            self::assertInstanceOf(ChildHygienePoisonException::class, $terminatedFailure);
            self::assertStringContainsString('scoped reset exploded', $terminatedFailure->getMessage());
            self::assertInstanceOf(RuntimeException::class, $terminatedFailure->getPrevious());
            self::assertNotNull($capturedTmpDir);
            self::assertDirectoryDoesNotExist($capturedTmpDir, 'Per-request temp dir must still be removed on reset failure.');
        }

        // Case 2: AuthManager::forgetGuards() throws when armed inside controller -> also routes to poisonTerminator
        $authContainer = new Container();
        $failingAuth = new class($authContainer) extends AuthManager {
            public bool $failOnForget = false;

            public function forgetGuards(): static
            {
                if ($this->failOnForget) {
                    throw new RuntimeException('auth guard reset exploded');
                }

                return parent::forgetGuards();
            }
        };
        $authContainer->instance('auth', $failingAuth);

        $authTerminated = null;
        $authGuard = new FpmChildHygieneGuard($this->tmpBase);
        $authTmpDir = null;
        $authMiddleware = new ContextRequestBoundaryMiddleware(
            boundary: $this->makeContextBoundary($authContainer),
            problemTypePrefix: 'urn:app:error:',
            hygieneGuard: $authGuard,
            poisonTerminator: static function (ChildHygienePoisonException $failure) use (&$authTerminated): never {
                $authTerminated = $failure;
                throw new RuntimeException('AUTH_RESET_POISON_INTERCEPTED', ChildHygienePoisonException::POISON_EXIT, $failure);
            },
        );

        try {
            $authMiddleware->handle(
                Request::create('/api/v1/auth-reset-fail', 'GET'),
                static function () use ($failingAuth, $authGuard, &$authTmpDir): Response {
                    $authTmpDir = $authGuard->requestTmpDir();
                    file_put_contents($authTmpDir.'/scratch.txt', 'ephemeral');
                    $failingAuth->failOnForget = true;

                    return new Response('ok', 200);
                },
            );
            self::fail('Expected poisonTerminator to be invoked when AuthManager::forgetGuards() throws.');
        } catch (RuntimeException $intercepted) {
            self::assertSame('AUTH_RESET_POISON_INTERCEPTED', $intercepted->getMessage());
            self::assertInstanceOf(ChildHygienePoisonException::class, $authTerminated);
            self::assertStringContainsString('auth guard reset exploded', $authTerminated->getMessage());
            self::assertNotNull($authTmpDir);
            self::assertDirectoryDoesNotExist($authTmpDir);
        }

        // Case 3: Best-effort framework reset runs on RuntimePoisoned branch without masking RuntimePoisoned.
        $scopedResetCount = 0;
        $poisonContainer = new Container();
        $poisonContainer->scoped('poison.scoped', static function () use (&$scopedResetCount): stdClass {
            $scopedResetCount++;

            return new stdClass();
        });
        $poisonMiddleware = new ContextRequestBoundaryMiddleware(
            boundary: $this->makeContextBoundary($poisonContainer),
            problemTypePrefix: 'urn:app:error:',
            hygieneGuard: new FpmChildHygieneGuard($this->tmpBase),
        );

        $beforeInstance = null;
        try {
            $poisonMiddleware->handle(
                Request::create('/api/v1/fatal', 'GET'),
                static function () use ($poisonContainer, &$beforeInstance): never {
                    $beforeInstance = $poisonContainer->make('poison.scoped');
                    throw new RuntimePoisoned();
                },
            );
            self::fail('Expected RuntimePoisoned to propagate.');
        } catch (RuntimePoisoned) {
            self::assertNotSame(
                $beforeInstance,
                $poisonContainer->make('poison.scoped'),
                'Best-effort resetFrameworkState() must clear scoped instances on RuntimePoisoned.',
            );
            self::assertSame(2, $scopedResetCount);
        }
    }

    private function loadIlluminateHelpers(): void
    {
        $illuminateDir = dirname((string) (new \ReflectionClass(Application::class))->getFileName(), 2);
        foreach ([
            $illuminateDir.'/Collections/functions.php',
            $illuminateDir.'/Collections/helpers.php',
            $illuminateDir.'/Support/functions.php',
            $illuminateDir.'/Support/helpers.php',
            $illuminateDir.'/Foundation/helpers.php',
        ] as $helperFile) {
            if (is_file($helperFile)) {
                require_once $helperFile;
            }
        }
    }

    public static function makeFakeGuard(): Guard
    {
        return new class implements Guard {
            private ?Authenticatable $user = null;

            public function check(): bool
            {
                return $this->user !== null;
            }

            public function guest(): bool
            {
                return $this->user === null;
            }

            public function user(): ?Authenticatable
            {
                return $this->user;
            }

            public function id(): int|string|null
            {
                return $this->user?->getAuthIdentifier();
            }

            /** @param array<string, mixed> $credentials */
            public function validate(array $credentials = []): bool
            {
                return false;
            }

            public function hasUser(): bool
            {
                return $this->user !== null;
            }

            public function setUser(Authenticatable $user): static
            {
                $this->user = $user;

                return $this;
            }
        };
    }

    public function testLivePostgresTransactionLeakIfPgDsnConfigured(): void
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (!is_string($dsn) || trim($dsn) === '') {
            // Deterministic behavioral assertion when PG DSN is absent (never skips per S18).
            $guard = new FpmChildHygieneGuard($this->tmpBase);
            $guard->beginRequest();
            $guard->assertCleanExit([], [], static fn (): bool => false);
            self::assertSame($this->originalCwd, getcwd());

            return;
        }

        // Fail-loud: PDOException must propagate untouched if FLEXCRM_TEST_PG_DSN is unreachable.
        $user = getenv('FLEXCRM_TEST_PG_USER');
        $pass = getenv('FLEXCRM_TEST_PG_PASSWORD');
        $pdo = new PDO(
            $dsn,
            is_string($user) ? $user : null,
            is_string($pass) ? $pass : null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
            ],
        );

        $guard = new FpmChildHygieneGuard($this->tmpBase);
        $guard->beginRequest();
        $guard->assertCleanExit(['pg' => $pdo], [], static fn (): bool => false);

        $guard->beginRequest();
        $pdo->beginTransaction();
        try {
            $guard->assertCleanExit(['pg' => $pdo], [], static fn (): bool => false);
            self::fail('Expected ChildHygienePoisonException on uncommitted live PG 19 transaction.');
        } catch (ChildHygienePoisonException $e) {
            self::assertStringContainsString('open transaction', strtolower($e->getMessage()));
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function makeContextBoundary(?Container $container = null): ContextRequestBoundary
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
                throw new \LogicException('Unused');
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

        $selection = Selection::tenant(
            new IsolationIdentity('account', '0194f3a0-0001-7000-8000-000000000001'),
            new ProfileRef('tenant', 1),
            [],
            new BindingExpectation('pg:acc-1', '0194f3a0-0001-7000-8000-000000000001', '1'),
        );

        return new ContextRequestBoundary($runtime, $container ?? new Container(), static fn (): Selection => $selection);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            $path = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                @unlink($path);
            } else {
                @rmdir($path);
            }
        }
        @rmdir($dir);
    }
}
