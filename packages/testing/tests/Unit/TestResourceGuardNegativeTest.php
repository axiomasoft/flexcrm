<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\TestGuardConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TestResourceGuardNegativeTest extends TestCase
{
    public static function factors(): iterable
    {
        yield 'environment local' => ['local', 'unit_test_1234abcd_cp', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'environment staging' => ['staging', 'unit_test_1234abcd_cp', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'environment production' => ['production', 'unit_test_1234abcd_cp', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'environment unset' => ['', 'unit_test_1234abcd_cp', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'name' => ['testing', 'dev_crm', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'raw clone without tag' => ['testing', 'unit_test_1234abcd_cp', '127.0.0.1', null, true];
        yield 'wrong comment prefix' => ['testing', 'unit_test_1234abcd_cp', '127.0.0.1', 'other-test-run:1234abcd:kind=cp:pid=123', true];
        yield 'host' => ['testing', 'unit_test_1234abcd_cp', 'prod-db.internal', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'empty allowed host list' => ['testing', 'unit_test_1234abcd_cp', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false, ''];
        yield 'foreign run in database name' => ['testing', 'unit_test_00000000_cp', '127.0.0.1', 'unit-test-run:1234abcd:kind=cp:pid=123', false];
        yield 'foreign run in comment' => ['testing', 'unit_test_1234abcd_cp', '127.0.0.1', 'unit-test-run:00000000:kind=cp:pid=123', true];
    }

    #[DataProvider('factors')]
    public function testGuardAbortsWithExit99BeforeDestructiveSql(
        string $env,
        string $database,
        string $host,
        ?string $comment,
        bool $catalogAccess,
        string $allowedHosts = '127.0.0.1',
    ): void {
        [$status, $output] = $this->runGuard($env, $database, $host, $comment, $allowedHosts);
        self::assertSame(99, $status);
        self::assertSame($catalogAccess ? ['CATALOG'] : [], $output);
    }

    public function testAcceptsAnOwnedAccountWithTheActiveRunId(): void
    {
        self::assertSame([0, ['CATALOG', 'DESTRUCTIVE SQL']],
            $this->runGuard('testing', 'acc_1234567890abcdef_sim_1234abcd', '127.0.0.1', 'unit-test-run:1234abcd:kind=account:pid=123'));
    }

    private function runGuard(string $env, string $database, string $host, ?string $comment, string $allowedHosts = '127.0.0.1'): array
    {
        $script = <<<'PHP'
            require $argv[1];
            $catalog = new class ($argv[3], $argv[4]) implements FlexChassis\Testing\DatabaseCatalog {
                public function __construct(private string $hostName, private string $tag) {}
                public function host(): string { return $this->hostName; }
                public function ownership(string $database): array {
                    fwrite(STDOUT, "CATALOG\n");
                    return ['oid' => 123, 'comment' => $this->tag === '' ? null : $this->tag];
                }
            };
            try {
                (new FlexChassis\Testing\TestResourceGuard(FlexChassis\Testing\TestGuardConfig::forPrefix('unit'), $catalog))
                    ->assertOwnedDestructiveTarget($argv[2]);
                fwrite(STDOUT, "DESTRUCTIVE SQL\n");
            } catch (FlexChassis\Testing\UnsafeDatabaseTargetException $exception) {
                FlexChassis\Testing\LaravelDestructiveGuard::abort($exception);
            }
            PHP;
        $config = TestGuardConfig::forPrefix('unit');
        $process = proc_open([PHP_BINARY, '-r', $script, dirname(__DIR__, 3).'/runtime/src/bootstrap.php', $database, $host, $comment ?? ''],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_replace(getenv(), [
                'APP_ENV' => $env, $config->runIdEnvVar => '1234abcd', $config->allowedDbHostsEnvVar => $allowedHosts,
            ]));
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout === '' ? [] : explode("\n", $stdout)];
    }
}
