<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\RuntimeServiceProvider;
use FlexChassis\Runtime\Service;
use FlexChassis\Testing\ModuleTestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ServiceBootTest extends ModuleTestCase
{
    public static function cells(): iterable
    {
        yield 'central' => ['central'];
        yield 'crm' => ['crm'];
        yield 'files' => ['files'];
        yield 'messenger' => ['messenger'];
        yield 'feed' => ['feed'];
        yield 'ai' => ['ai'];
    }

    public function testCellBootstrapPinsRuntimeSettingsAndMountsHealthRoutes(): void
    {
        $root = dirname(__DIR__, 4);
        $cell = getenv('TEST_SERVICE_PATH') ?: $root.'/apps/central';
        $this->assertCellBootsCleanly($cell, testReadyAndProxy: true);
    }

    #[DataProvider('cells')]
    public function testAllSixCellsBootWithPinnedSecurityAndMigrationInvariants(string $cellName): void
    {
        $root = dirname(__DIR__, 4);
        $this->assertCellBootsCleanly($root.'/apps/'.$cellName, testReadyAndProxy: false);
    }

    public function testConfigureRejectsInvalidManifestAndPersistentConnections(): void
    {
        $scratch = sys_get_temp_dir().'/service-invalid-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        try {
            try {
                Service::configure($scratch, 'central');
                self::fail('Missing service.json must fail.');
            } catch (RuntimeException) {
            }

            file_put_contents($scratch.'/service.json', json_encode([
                'id' => 'other-cell',
                'db' => ['schemas' => ['crm'], 'roles' => ['runtime' => 'crm_runtime']],
                'processes' => ['worker' => ['queues' => ['crm']]],
            ], JSON_THROW_ON_ERROR));
            try {
                Service::configure($scratch, 'crm');
                self::fail('Mismatched serviceId must fail.');
            } catch (RuntimeException) {
            }

            file_put_contents($scratch.'/service.json', json_encode([
                'id' => 'crm',
                'db' => ['schemas' => ['public'], 'roles' => ['runtime' => 'crm_runtime']],
                'processes' => ['worker' => ['queues' => ['crm']]],
            ], JSON_THROW_ON_ERROR));
            $this->expectException(RuntimeException::class);
            Service::configure($scratch, 'crm');
        } finally {
            if (is_file($scratch.'/service.json')) {
                unlink($scratch.'/service.json');
            }
            rmdir($scratch);
        }
    }

    public function testBootRejectsPersistentPdoOption(): void
    {
        $scratch = sys_get_temp_dir().'/service-persist-'.bin2hex(random_bytes(8));
        mkdir($scratch.'/config', 0700, true);
        mkdir($scratch.'/routes', 0700, true);
        file_put_contents($scratch.'/service.json', json_encode([
            'id' => 'probe-cell',
            'db' => ['plane' => 'central', 'schemas' => ['crm'], 'roles' => ['runtime' => 'probe_runtime']],
            'processes' => ['worker' => ['queues' => ['probe-q']]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($scratch.'/config/app.php', "<?php return ['env' => 'testing', 'timezone' => 'UTC'];\n");
        file_put_contents($scratch.'/config/database.php', "<?php return ['default' => 'pgsql', 'connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'db', 'username' => 'probe_runtime', 'options' => [\\PDO::ATTR_PERSISTENT => true]]]];\n");
        foreach (['web.php', 'api.php', 'console.php'] as $route) {
            file_put_contents($scratch.'/routes/'.$route, "<?php\n");
        }
        $paths = ['APP_PACKAGES_CACHE' => $scratch.'/packages.php', 'APP_SERVICES_CACHE' => $scratch.'/services.php'];
        foreach ($paths as $key => $path) {
            putenv($key.'='.$path);
            $_ENV[$key] = $_SERVER[$key] = $path;
        }
        $restore = false;
        try {
            $app = Service::configure($scratch, 'probe-cell')->create();
            $app->afterBootstrapping(HandleExceptions::class, static function () use (&$restore): void {
                $restore = true;
            });
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Persistent PostgreSQL PDO connections are forbidden');
            $app->make(Kernel::class)->bootstrap();
        } finally {
            if ($restore) {
                restore_error_handler();
                restore_exception_handler();
            }
            foreach ($paths as $key => $path) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
                if (is_file($path)) {
                    unlink($path);
                }
            }
            foreach (['service.json', 'config/app.php', 'config/database.php', 'routes/web.php', 'routes/api.php', 'routes/console.php'] as $rel) {
                if (is_file($scratch.'/'.$rel)) {
                    unlink($scratch.'/'.$rel);
                }
            }
            rmdir($scratch.'/config');
            rmdir($scratch.'/routes');
            rmdir($scratch);
        }
    }

    private function assertCellBootsCleanly(string $cell, bool $testReadyAndProxy): void
    {
        $manifest = json_decode(file_get_contents($cell.'/service.json'), true, flags: JSON_THROW_ON_ERROR);
        $namespace = str_replace('-', '_', $manifest['id']);
        $scratch = sys_get_temp_dir().'/service-unit-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);

        $paths = [
            'APP_PACKAGES_CACHE' => $scratch.'/packages.php',
            'APP_SERVICES_CACHE' => $scratch.'/services.php',
        ];
        foreach ($paths as $key => $path) {
            putenv($key.'='.$path);
            $_ENV[$key] = $_SERVER[$key] = $path;
        }
        $previousTrustedProxy = getenv('TRUSTED_PROXY');
        putenv('TRUSTED_PROXY=*');
        $_ENV['TRUSTED_PROXY'] = $_SERVER['TRUSTED_PROXY'] = '*';
        $restore = false;
        try {
            /** @var Application $app */
            $app = require $cell.'/bootstrap/app.php';
            $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
                $cfg = $app->make('config');
                self::assertFalse($cfg->get('packman.schema.auto_load_migrations'));
                $cfg->set('runtime.pinned_config_false', ['packman.schema.auto_load_migrations']);
                $cfg->set('packman.schema.auto_load_migrations', true);
            });
            $app->afterBootstrapping(RegisterProviders::class, static function (Application $app): void {
                self::assertFalse($app->make('config')->get('packman.schema.auto_load_migrations'));
                $app->make('config')->set('packman.schema.auto_load_migrations', true);
            });
            $restore = true;
            $app->make(Kernel::class)->bootstrap();
            $config = $app->make('config');
            self::assertSame(false, $config->get('packman.schema.auto_load_migrations'));
            self::assertSame(
                $app->make(\FlexChassis\Kernel\Database\StateMachineSqlGuard::class),
                $app->make(\FlexChassis\Kernel\Database\StateMachineSqlGuard::class),
            );
            self::assertSame(false, $config->get('cache.serializable_classes'));
            self::assertSame('local', $config->get('runtime.trusted_proxy'));
            self::assertSame($namespace.'_cache_', $config->get('cache.prefix'));
            self::assertSame($namespace === 'messenger' ? 'comms_' : $namespace.'_', $config->get('database.redis.options.prefix'));
            $sessionStore = $namespace === 'central' ? 'flexcrm_session' : $namespace.'_session';
            self::assertSame($sessionStore, $config->get('session.store'));
            self::assertSame(2, $config->get('database.redis.session.database'));
            self::assertSame('central', $config->get('queue.failed.database'));
            self::assertSame(['central'], $config->get('tenant.central_cache_stores'));
            $queueNamespace = $manifest['processes']['worker']['queue_namespace'] ?? $namespace;
            self::assertSame($queueNamespace.':'.$manifest['processes']['worker']['queues'][0], $config->get('queue.connections.database.queue'));
            self::assertSame(implode(',', [...$manifest['db']['schemas'], 'ext', 'pg_temp']), $config->get('database.connections.pgsql.search_path'));
            self::assertTrue($config->get('database.connections.pgsql.options')[Pgsql::ATTR_DISABLE_PREPARES]);
            self::assertFalse($config->get('database.connections.pgsql.options')[PDO::ATTR_PERSISTENT]);
            self::assertSame('127.0.0.1', $config->get('database.connections.pgsql.host'));
            self::assertSame('1', $config->get('database.redis.central.port'));
            self::assertStringEndsWith('/runs/'.getenv('FLEXCRM_TEST_RUN_ID'), $app->storagePath());
            foreach ($app->make('migrator')->paths() as $path) {
                self::assertDoesNotMatchRegularExpression('#(?:^|/)(?:vendor/(?:axiomasoft|knowkit|agentools)|\.private(?:-vendor)?)(?:/|$)#', $path);
            }

            $routes = $app->make('router')->getRoutes();
            $live = $routes->match(Request::create('/up'));
            $ready = $routes->match(Request::create('/ready'));
            self::assertSame('up', $live->uri());
            self::assertSame('ready', $ready->uri());
            self::assertSame([], $ready->middleware());
            self::assertArrayHasKey('runtime:progress-check', $app->make(Kernel::class)->all());

            if ($testReadyAndProxy) {
                $db = $this->createMock(Connection::class);
                $db->expects(self::exactly(2))->method('selectOne')
                    ->with(self::stringContains('consumer_diagnostics_v1'), [], false)
                    ->willReturnOnConsecutiveCalls((object) ['pending_deliveries_count' => 12345], null);
                $manager = $this->createStub(DatabaseManager::class);
                $manager->method('connection')->willReturn($db);
                $app->instance('db', $manager);
                $app->instance(DatabaseManager::class, $manager);
                self::assertSame(200, $ready->run()->getStatusCode());
                self::assertSame(503, $ready->run()->getStatusCode());

                $http = $app->make(HttpKernel::class);
                $publicPeer = Request::create('/up', 'GET', [], [], [], [
                    'REMOTE_ADDR' => '203.0.113.5',
                    'HTTP_X_FORWARDED_FOR' => '198.51.100.2',
                ]);
                $http->handle($publicPeer);
                self::assertSame('203.0.113.5', $publicPeer->ip());

                $rfc1918Peer = Request::create('/up', 'GET', [], [], [], [
                    'REMOTE_ADDR' => '10.1.2.3',
                    'HTTP_X_FORWARDED_FOR' => '198.51.100.2',
                ]);
                $http->handle($rfc1918Peer);
                self::assertSame('198.51.100.2', $rfc1918Peer->ip());
            }
        } finally {
            if ($restore) {
                restore_error_handler();
                restore_exception_handler();
            }
            if ($previousTrustedProxy === false) {
                putenv('TRUSTED_PROXY');
                unset($_ENV['TRUSTED_PROXY'], $_SERVER['TRUSTED_PROXY']);
            } else {
                putenv('TRUSTED_PROXY='.$previousTrustedProxy);
                $_ENV['TRUSTED_PROXY'] = $_SERVER['TRUSTED_PROXY'] = $previousTrustedProxy;
            }
            foreach ($paths as $key => $path) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($scratch);
        }
    }
}
