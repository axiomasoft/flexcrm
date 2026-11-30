<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Kernel\Database\UnsafeMigrationDownException;
use PHPUnit\Framework\TestCase;

final class ArtisanDestructiveGuardTest extends TestCase
{
    public function testMigrateFreshCannotBypassProcessEnvironmentWithEnvOption(): void
    {
        [$status, $errors] = $this->runMigrateFresh([
            'APP_ENV' => 'local',
            'CHASSIS_UNIT_TEST' => '',
            'DB_DATABASE' => 'flexcrm_test_1234abcd_cp',
            'FLEXCRM_TEST_RUN_ID' => '1234abcd',
            'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1',
            'FLEXCRM_CONFIRM_DESTRUCTIVE_DB' => 'flexcrm_test_1234abcd_cp',
        ]);
        self::assertSame(99, $status, $errors);
        self::assertStringContainsString('APP_ENV=testing', $errors);
    }

    public function testMigrateFreshRequiresExplicitDatabaseConfirmation(): void
    {
        [$status, $errors] = $this->runMigrateFresh([
            'APP_ENV' => 'testing',
            'CHASSIS_UNIT_TEST' => '',
            'DB_DATABASE' => 'flexcrm_test_1234abcd_cp',
            'FLEXCRM_TEST_RUN_ID' => '1234abcd',
            'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1',
            'FLEXCRM_CONFIRM_DESTRUCTIVE_DB' => 'wrong_db_name',
        ]);
        self::assertSame(99, $status, $errors);
        self::assertStringContainsString('Confirm the exact database name', $errors);
    }

    public function testBootConfiguresKernelMigrationDownGuardForHostEnvVars(): void
    {
        $service = getenv('TEST_SERVICE_PATH') ?: dirname(__DIR__, 4).'/apps/control-plane';
        $scratch = sys_get_temp_dir().'/guard-down-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        $paths = ['APP_PACKAGES_CACHE' => $scratch.'/packages.php', 'APP_SERVICES_CACHE' => $scratch.'/services.php'];
        foreach ($paths as $k => $path) {
            putenv($k.'='.$path);
            $_ENV[$k] = $_SERVER[$k] = $path;
        }
        try {
            require $service.'/bootstrap/app.php';
            $this->expectException(UnsafeMigrationDownException::class);
            $this->expectExceptionCode(99);
            MigrationDownGuard::assertAllowed('pgsql', envResolver: static fn (string $k): ?string => match ($k) {
                'APP_ENV' => 'testing',
                'FLEXCRM_TEST_RUN_ID' => '1234abcd',
                'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1',
                'FLEXCRM_CONFIRM_DESTRUCTIVE_DB' => 'dev_crm',
                default => null,
            }, configResolver: static fn (string $k, mixed $d = null): mixed => match ($k) {
                'app.env' => 'testing',
                'database.connections.pgsql.host' => '127.0.0.1',
                'database.connections.pgsql.database' => 'dev_crm',
                default => $d,
            });
        } finally {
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

    /** @param array<string, string> $envOverrides
     *  @return array{int, string}
     */
    private function runMigrateFresh(array $envOverrides): array
    {
        $service = getenv('TEST_SERVICE_PATH') ?: dirname(__DIR__, 4).'/apps/control-plane';
        $autoload = getenv('TEST_FRAMEWORK_AUTOLOAD') ?: $service.'/vendor/autoload.php';
        $scratch = sys_get_temp_dir().'/guard-console-'.bin2hex(random_bytes(8));
        mkdir($scratch, 0700);
        $command = <<<'PHP'
            require $argv[1];
            $app = require $argv[2].'/bootstrap/app.php';
            $input = new Symfony\Component\Console\Input\ArrayInput(['command' => 'migrate:fresh', '--env' => 'testing', '--force' => true]);
            $console = $app->make(Illuminate\Contracts\Console\Kernel::class);
            exit($console->handle($input, new Symfony\Component\Console\Output\ConsoleOutput()));
            PHP;
        try {
            $process = proc_open([PHP_BINARY, '-r', $command, $autoload, $service], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                null, array_replace(getenv(), $envOverrides, [
                    'APP_PACKAGES_CACHE' => $scratch.'/packages.php',
                    'APP_SERVICES_CACHE' => $scratch.'/services.php',
                ]));
            self::assertIsResource($process);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            return [proc_close($process), $output.$errors];
        } finally {
            foreach (glob($scratch.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($scratch);
        }
    }
}
