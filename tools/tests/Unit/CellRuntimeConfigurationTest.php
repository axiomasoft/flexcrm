<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Data\CellManifest;
use Flex\Runtime\RuntimeServiceProvider;
use Flex\Runtime\TenantQueueRegistrar;
use FlexCrm\Modules\Identity\Infrastructure\IdentityAuthBindings;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Queue\QueueServiceProvider;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Each bootstrap owns process-wide Laravel callbacks, environment keys and service aliases. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CellRuntimeConfigurationTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function distributedCells(): iterable
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/architecture/manifests/cells.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['cells'] as $cell) {
            yield $cell['id'] => [$cell['id']];
        }
    }

    #[DataProvider('distributedCells')]
    public function testDistributedCellBootsWithItsOwnQueueFailureStore(string $cell): void
    {
        $root = dirname(__DIR__, 3).'/apps/'.$cell;
        $manifest = CellManifest::load($root, $cell);
        foreach ([
            'DB_USERNAME' => $manifest->runtimeRole,
            'DB_DATABASE' => $cell.'_test',
            'DB_PASSWORD' => $cell.'_tenant_test',
            'DB_CENTRAL_PASSWORD' => $cell.'_queue_test',
            'DB_CENTRAL_DATABASE' => $cell.'_queue_test',
            'DB_CENTRAL_USERNAME' => $cell.'_queue_role',
        ] as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        $app = require $root.'/bootstrap/app.php';

        // Load only the host configuration owned by the platform. Optional modules require
        // their own app-specific dependencies and have separate service boot tests.
        $configPath = sys_get_temp_dir().'/flexcrm-runtime-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($configPath, 0700));
        try {
            foreach (['app', 'database', 'queue', 'cache', 'tenant', 'runtime', 'session'] as $name) {
                $source = $root.'/config/'.$name.'.php';
                if (is_file($source)) {
                    self::assertTrue(symlink($source, $configPath.'/'.$name.'.php'));
                }
            }
            $app->useConfigPath($configPath);
            $app->bootstrapWith([LoadConfiguration::class]);
        } finally {
            foreach (glob($configPath.'/*.php') ?: [] as $file) {
                unlink($file);
            }
            rmdir($configPath);
        }

        $app->register(DatabaseServiceProvider::class);
        $app->register(QueueServiceProvider::class);
        if ($cell === 'central') {
            IdentityAuthBindings::configure($app);
        }
        $provider = $app->register(RuntimeServiceProvider::class);
        $app->call([$provider, 'boot']);

        $runtime = $app->make(RuntimeOptions::class);
        self::assertSame(RuntimeTopology::Distributed, $runtime->topology);
        self::assertSame($manifest->queues, $runtime->queueNames);

        $config = $app->make(Repository::class);
        self::assertSame($cell.'_', $config->string('database.redis.options.prefix'));
        self::assertSame('central', $config->string('queue.failed.database'));
        self::assertSame($cell === 'central' ? $cell.'_test' : $cell.'_queue_test', $config->string('database.connections.central.database'));
        self::assertSame($cell === 'central' ? $manifest->runtimeRole : $cell.'_queue_role', $config->string('database.connections.central.username'));

        self::assertSame($cell === 'central' ? $cell.'_tenant_test' : $cell.'_queue_test', $config->string('database.connections.central.password'));

        $config->set('database.connections.central.username', null);
        $this->expectException(LogicException::class);
        TenantQueueRegistrar::assertBootInvariants($config);
    }
}
