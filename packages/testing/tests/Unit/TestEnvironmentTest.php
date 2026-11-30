<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\TestEnvironment;
use FlexChassis\Testing\TestGuardConfig;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TestEnvironmentTest extends TestCase
{
    public static function forbiddenSinkholeVars(): iterable
    {
        yield 'DB_URL set' => [['DB_URL' => 'pgsql://127.0.0.1:5432/app'], 'Connection URLs'];
        yield 'REDIS_URL set' => [['REDIS_URL' => 'redis://127.0.0.1:6379/0'], 'Connection URLs'];
        yield 'DB_HOST not loopback' => [['DB_HOST' => 'postgres'], 'sinkhole'];
        yield 'DB_PORT not 1' => [['DB_PORT' => '5432'], 'sinkhole'];
        yield 'REDIS_HOST not loopback' => [['REDIS_HOST' => 'redis'], 'sinkhole'];
        yield 'REDIS_PORT not 1' => [['REDIS_PORT' => '6379'], 'sinkhole'];
    }

    /** @param array<string, string> $overrides */
    #[DataProvider('forbiddenSinkholeVars')]
    public function testUnitSinkholeRejectsNonIsolatedEnvironment(array $overrides, string $expectedMessage): void
    {
        $base = [
            'APP_ENV' => 'testing',
            'CHASSIS_UNIT_TEST' => '1',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
            'DB_URL' => '',
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '1',
            'REDIS_URL' => '',
            'UNIT_TEST_RUN_ID' => '1234abcd',
        ];
        $script = <<<'PHP'
            require $argv[1];
            require $argv[2];
            $app = new Illuminate\Foundation\Application($argv[3]);
            try {
                FlexChassis\Testing\TestEnvironment::configure($app, FlexChassis\Testing\TestGuardConfig::forPrefix('unit'));
                fwrite(STDOUT, "OK\n");
            } catch (RuntimeException $e) {
                fwrite(STDERR, $e->getMessage()."\n");
                exit(2);
            }
            PHP;
        $autoload = getenv('TEST_FRAMEWORK_AUTOLOAD') ?: dirname(__DIR__, 4).'/apps/control-plane/vendor/autoload.php';
        $bootstrap = dirname(__DIR__, 3).'/runtime/src/bootstrap.php';
        $cell = dirname(__DIR__, 4).'/apps/control-plane';

        $process = proc_open(
            [PHP_BINARY, '-r', $script, $autoload, $bootstrap, $cell],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_replace(getenv(), $base, $overrides),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($process), $stdout.$stderr);
        self::assertStringContainsString($expectedMessage, $stderr);
    }

    public function testUnitModeRejectsCachedConfigFile(): void
    {
        $scratch = sys_get_temp_dir().'/env-cached-cfg-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        $cachedConfig = $scratch.'/config.php';
        file_put_contents($cachedConfig, "<?php return [];\n");
        $app = new Application($scratch);
        $previous = getenv('APP_CONFIG_CACHE');
        putenv('APP_CONFIG_CACHE='.$cachedConfig);
        $_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = $cachedConfig;
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Cached configuration is forbidden in unit tests.');
            TestEnvironment::configure($app, TestGuardConfig::forPrefix('flexcrm'));
        } finally {
            if ($previous === false) {
                putenv('APP_CONFIG_CACHE');
                unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);
            } else {
                putenv('APP_CONFIG_CACHE='.$previous);
                $_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = $previous;
            }
            unlink($cachedConfig);
            rmdir($scratch);
        }
    }
}
