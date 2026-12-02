<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Database\DatabaseConfigFactory;
use FlexChassis\Runtime\Http\CellBootstrap;
use FlexChassis\Runtime\Http\CellBootstrapConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class CellBootstrapAndDatabaseFactoryTest extends TestCase
{
    private const array CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    public function testPositiveDatabaseFactoryPinsPgBouncerSafePdoOptions(): void
    {
        $connections = DatabaseConfigFactory::make('crm', 'sales,tasks,ext,pg_temp', []);

        self::assertSame(['control', 'tenant', 'pgsql_direct'], array_keys($connections));
        foreach ($connections as $name => $connection) {
            self::assertSame('pgsql', $connection['driver'], $name);
            self::assertFalse($connection['options'][PDO::ATTR_PERSISTENT], $name);
            self::assertFalse($connection['options'][PDO::ATTR_EMULATE_PREPARES], $name);
            self::assertTrue($connection['options'][Pgsql::ATTR_DISABLE_PREPARES], $name);
            self::assertSame('verify-full', $connection['sslmode'], $name);
            self::assertSame('sales,tasks,ext,pg_temp', $connection['search_path'], $name);
        }
        self::assertSame(DatabaseConfigFactory::PGBOUNCER_PORT, $connections['control']['port']);
        self::assertSame(DatabaseConfigFactory::PGBOUNCER_PORT, $connections['tenant']['port']);
        self::assertSame('crm_runtime', $connections['tenant']['username']);
        self::assertSame(DatabaseConfigFactory::POSTGRES_PORT, $connections['pgsql_direct']['port']);
        self::assertSame('crm_migrator', $connections['pgsql_direct']['username']);

        $overridden = DatabaseConfigFactory::make('crm', 'sales,ext', ['DB_SSLMODE' => 'require', 'DB_PGBOUNCER_HOST' => 'pgbouncer']);
        self::assertSame('require', $overridden['tenant']['sslmode']);
        self::assertSame('pgbouncer', $overridden['tenant']['host']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidFactoryInputs(): iterable
    {
        yield 'empty search path' => ['crm', ''];
        yield 'blank search path' => ['crm', '   '];
        yield 'empty cell id' => ['', 'sales,ext'];
        yield 'uppercase cell id' => ['Crm', 'sales,ext'];
        yield 'injected cell id' => ["crm'; DROP ROLE x; --", 'sales,ext'];
        yield 'system schema' => ['crm', 'pg_catalog,sales'];
    }

    #[DataProvider('invalidFactoryInputs')]
    public function testNegativeFactoryRejectsInvalidCellOrSearchPath(string $cellId, string $searchPath): void
    {
        $this->expectException(InvalidArgumentException::class);

        $connections = DatabaseConfigFactory::make($cellId, $searchPath, []);
        self::fail('Accepted invalid input: '.json_encode(array_keys($connections)));
    }

    public function testNegativeFactoryRejectsUnknownSslMode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $connections = DatabaseConfigFactory::make('crm', 'sales,ext', ['DB_SSLMODE' => 'off']);
        self::fail('Accepted invalid sslmode: '.json_encode(array_keys($connections)));
    }

    public function testPositiveAllSixCellBootstrapsAreAtMostTwentyLinesAndUseCellBootstrap(): void
    {
        $root = dirname(__DIR__, 4);
        foreach (self::CELLS as $cell) {
            $path = $root.'/apps/'.$cell.'/bootstrap/app.php';
            $source = (string) file_get_contents($path);
            $nonEmpty = array_filter(preg_split('/\R/', $source) ?: [], static fn (string $line): bool => trim($line) !== '');

            self::assertLessThanOrEqual(20, count($nonEmpty), $cell.' bootstrap exceeds 20 non-empty LOC');
            self::assertStringContainsString('CellBootstrap::create(new CellBootstrapConfig(', $source, $cell);
            self::assertStringContainsString("cellId: '".$cell."'", $source, $cell);
            self::assertStringContainsString("errorUrnPrefix: 'urn:flexcrm:error:'", $source, $cell);
            self::assertStringContainsString("testGuardPrefix: 'flexcrm'", $source, $cell);
            self::assertStringNotContainsString('Service::configure', $source, $cell);
        }

        self::assertStringContainsString(
            "'database.redis.options.prefix' => 'comms_'",
            (string) file_get_contents($root.'/apps/messenger/bootstrap/app.php'),
            'Messenger keeps its legacy Redis prefix across the process split.',
        );
    }

    public function testPositiveCellBootstrapAppliesHostConfigConnectionsAndSchedulerPolicy(): void
    {
        $scratch = sys_get_temp_dir().'/cell-bootstrap-'.bin2hex(random_bytes(8));
        mkdir($scratch.'/config', 0700, true);
        mkdir($scratch.'/routes', 0700, true);
        file_put_contents($scratch.'/service.json', json_encode([
            'id' => 'probe-cell',
            'db' => ['plane' => 'central', 'schemas' => ['probe'], 'roles' => ['runtime' => 'probe_runtime']],
            'processes' => ['worker' => ['queues' => ['probe-q']]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($scratch.'/config/app.php', "<?php return ['env' => 'testing', 'timezone' => 'UTC'];\n");
        file_put_contents($scratch.'/config/database.php', "<?php return ['default' => 'pgsql', 'connections' => ['pgsql' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'db', 'username' => 'probe_runtime']]];\n");
        foreach (['web.php', 'api.php', 'console.php'] as $route) {
            file_put_contents($scratch.'/routes/'.$route, "<?php\n");
        }

        $previous = Schedule::$alwaysOnOneServer;
        try {
            Schedule::$alwaysOnOneServer = false;
            $app = CellBootstrap::create(new CellBootstrapConfig(
                basePath: $scratch,
                cellId: 'probe-cell',
                errorUrnPrefix: 'urn:probe:error',
                configOverrides: ['database.redis.options.prefix' => 'legacy_'],
            ));
            self::assertInstanceOf(Application::class, $app);
            self::assertTrue(Schedule::$alwaysOnOneServer, 'Every scheduled event must run on one server.');

            $app->bootstrapWith([LoadConfiguration::class]);
            $config = $app->make('config');

            self::assertSame('urn:probe:error:', $config->get('runtime.problem_type_prefix'));
            self::assertSame('redis_locks', $config->get('runtime.scheduler_lock_store'));
            self::assertSame('redis', $config->get('cache.stores.redis_locks.driver'));
            self::assertSame('legacy_', $config->get('database.redis.options.prefix'), 'Host overrides win over service defaults.');
            foreach (['control', 'tenant', 'pgsql_direct'] as $name) {
                $connection = $config->get('database.connections.'.$name);
                self::assertIsArray($connection, $name);
                self::assertTrue($connection['options'][Pgsql::ATTR_DISABLE_PREPARES], $name);
                self::assertSame($config->get('database.connections.pgsql.search_path'), $connection['search_path'], $name);
            }
            self::assertSame('probe_cell_migrator', $config->get('database.connections.pgsql_direct.username'));
        } finally {
            Schedule::$alwaysOnOneServer = $previous;
            foreach (['service.json', 'config/app.php', 'config/database.php', 'routes/web.php', 'routes/api.php', 'routes/console.php'] as $rel) {
                if (is_file($scratch.'/'.$rel)) {
                    unlink($scratch.'/'.$rel);
                }
            }
            foreach (['config', 'routes', ''] as $dir) {
                if (is_dir($scratch.'/'.$dir)) {
                    rmdir($scratch.'/'.$dir);
                }
            }
        }
    }

    public function testPositiveBoundaryMiddlewareReturnsRealResponseSynchronously(): void
    {
        $container = new Container();
        $boundary = new CellBootstrap(new ConnectionHygiene(new DatabaseManager($container, new ConnectionFactory($container))));
        $seen = false;

        $response = $boundary->handle(Request::create('/api/v1/probe', 'POST'), static function () use (&$seen): Response {
            $seen = true;

            return new Response('created', 201, ['X-Probe' => 'yes']);
        });

        self::assertTrue($seen);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('yes', $response->headers->get('X-Probe'));
    }

    public function testNegativeCellBootstrapConfigRejectsInvalidValues(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $config = new CellBootstrapConfig(basePath: '/tmp', cellId: 'Bad Cell');
        self::fail('Accepted invalid cell id '.$config->cellId);
    }
}
