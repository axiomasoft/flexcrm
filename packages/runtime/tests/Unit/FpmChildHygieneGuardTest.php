<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use Closure;
use FlexChassis\Runtime\Fpm\ChildHygienePoisonException;
use FlexChassis\Runtime\Fpm\FpmChildHygieneGuard;
use FlexChassis\Runtime\Http\ContextRequestBoundaryMiddleware;
use FlexChassis\Runtime\Observability\OtelPiiRedactor;
use FlexChassis\Runtime\RuntimeServiceProvider;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('getAttribute')->with(PDO::ATTR_PERSISTENT)->willReturn(false);

        $conn = $this->createStub(Connection::class);
        $conn->method('transactionLevel')->willReturn(0);
        $conn->method('getConfig')->with('options')->willReturn([PDO::ATTR_PERSISTENT => false]);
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

        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->method('getAttribute')->with(PDO::ATTR_PERSISTENT)->willReturn(false);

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

        $conn = $this->createStub(Connection::class);
        $conn->method('transactionLevel')->willReturn(1);
        $conn->method('getConfig')->with('options')->willReturn([]);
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

        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('getAttribute')->with(PDO::ATTR_PERSISTENT)->willReturn(true);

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
        $illuminateDir = dirname((string) (new \ReflectionClass(Application::class))->getFileName(), 2);
        foreach ([
            $illuminateDir.'/Collections/helpers.php',
            $illuminateDir.'/Support/helpers.php',
            $illuminateDir.'/Foundation/helpers.php',
        ] as $helperFile) {
            if (is_file($helperFile)) {
                require_once $helperFile;
            }
        }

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

        self::assertInstanceOf(FpmChildHygieneGuard::class, $app->make(FpmChildHygieneGuard::class));
        self::assertInstanceOf(OtelPiiRedactor::class, $app->make(OtelPiiRedactor::class));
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

    private function makeContextBoundary(): ContextRequestBoundary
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
                    'tenant',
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

        return new ContextRequestBoundary($runtime, new Container(), static fn (): Selection => $selection);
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
