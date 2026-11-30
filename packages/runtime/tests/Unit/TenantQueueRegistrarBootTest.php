<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\TenantQueueRegistrar;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TenantQueueRegistrarBootTest extends TestCase
{
    public function testAcceptsOnlyThePinnedQueueAndCacheSettings(): void
    {
        TenantQueueRegistrar::assertBootInvariants(self::configuration());
        self::assertTrue(true);
    }

    /** @return iterable<array{string, mixed}> */
    public static function unsafe(): iterable
    {
        yield 'database after_commit true' => ['queue.connections.database.after_commit', true];
        yield 'sync after_commit true' => ['queue.connections.sync.after_commit', true];
        yield 'database after_commit string' => ['queue.connections.database.after_commit', 'false'];
        yield 'sync after_commit null' => ['queue.connections.sync.after_commit', null];
        yield 'failed database pgsql' => ['queue.failed.database', 'pgsql'];
        yield 'empty central_cache_stores' => ['tenant.central_cache_stores', []];
        yield 'multiple central_cache_stores' => ['tenant.central_cache_stores', ['central', 'other']];
        yield 'empty string central_cache_stores' => ['tenant.central_cache_stores', ['']];
        yield 'associative central_cache_stores' => ['tenant.central_cache_stores', ['central' => 'central']];
    }

    #[DataProvider('unsafe')]
    public function testBootRejectsUnsafeConfiguration(string $key, mixed $value): void
    {
        $config = self::configuration();
        $config->set($key, $value);
        $this->expectException(LogicException::class);
        TenantQueueRegistrar::assertBootInvariants($config);
    }

    #[DataProvider('unsafe')]
    public function testApplicationBootFailsClosedOnUnsafeConfiguration(string $key, mixed $value): void
    {
        $root = dirname(__DIR__, 4);
        $cell = getenv('TEST_SERVICE_PATH') ?: $root.'/apps/control-plane';
        $scratch = sys_get_temp_dir().'/queue-boot-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        $paths = ['APP_PACKAGES_CACHE' => $scratch.'/packages.php', 'APP_SERVICES_CACHE' => $scratch.'/services.php'];
        foreach ($paths as $k => $path) {
            putenv($k.'='.$path);
            $_ENV[$k] = $_SERVER[$k] = $path;
        }
        $restore = false;
        try {
            /** @var Application $app */
            $app = require $cell.'/bootstrap/app.php';
            $app->afterBootstrapping(\Illuminate\Foundation\Bootstrap\HandleExceptions::class, static function () use (&$restore): void {
                $restore = true;
            });
            $app->booting(static function (Application $app) use ($key, $value): void {
                $app->make('config')->set($key, $value);
            });
            $this->expectException(LogicException::class);
            $app->make(Kernel::class)->bootstrap();
        } finally {
            if ($restore) {
                restore_error_handler();
                restore_exception_handler();
            }
            foreach ($paths as $k => $path) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($scratch);
        }
    }

    private static function configuration(): Repository
    {
        $config = new Repository();
        $config->set([
            'queue.connections.database.after_commit' => false,
            'queue.connections.sync.after_commit' => false,
            'queue.failed.database' => 'central',
            'tenant.central_cache_stores' => ['central'],
        ]);
        return $config;
    }
}
