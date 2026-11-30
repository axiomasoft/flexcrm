<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\ProvisioningScenarioTestCase;
use FlexChassis\Testing\TestGuardConfig;
use PHPUnit\Framework\Attributes\DataProvider;

final class GuardedPostgresNegativeTest extends ProvisioningScenarioTestCase
{
    protected function guardConfig(): TestGuardConfig
    {
        return TestGuardConfig::forPrefix('flexcrm');
    }

    public static function destructiveCases(): iterable
    {
        yield 'wrong APP_ENV' => [['APP_ENV' => 'local'], null];
        yield 'non-matching DB name' => [[], 'dev_crm'];
        yield 'wrong database run' => [['FLEXCRM_TEST_RUN_ID' => '00000000'], null];
        yield 'disallowed host' => [['TEST_PGHOST' => 'prod-db.internal'], null];
    }

    #[DataProvider('destructiveCases')]
    public function testRefusedChildTeardownLeavesPhysicalDatabaseUntouched(array $environment, ?string $targetOverride): void
    {
        $run = $this->guardConfig()->runId();
        $database = 'acc_'.bin2hex(random_bytes(8)).'_sim_'.$run;
        $this->createDatabase($database);
        $before = $this->catalog->ownership($database);
        self::assertNotNull($before);
        if (($environment['FLEXCRM_TEST_RUN_ID'] ?? null) === $run) {
            $environment['FLEXCRM_TEST_RUN_ID'] = '00000001';
        }
        $target = $targetOverride ?? $database;

        $code = <<<'PHP'
            require $argv[1];
            $config = FlexChassis\Testing\TestGuardConfig::forPrefix('flexcrm');
            $catalog = (new FlexChassis\Testing\PostgresAdmin(
                getenv('TEST_PGHOST'), getenv('TEST_PGPORT'), getenv('TEST_PGMAINTENANCE_DB'),
                getenv('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '',
            ))->catalog();
            try {
                (new FlexChassis\Testing\GuardedPostgresProvisioner($config, $catalog, new FlexChassis\Testing\TestRunJournal($config)))
                    ->drop($argv[2], $argv[2]);
            } catch (FlexChassis\Testing\UnsafeDatabaseTargetException $failure) {
                FlexChassis\Testing\LaravelDestructiveGuard::abort($failure);
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 3).'/runtime/src/bootstrap.php', $target],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_replace(getenv(), $environment));
        self::assertIsResource($process);
        fclose($pipes[0]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(99, proc_close($process), $error);
        self::assertSame($before, $this->catalog->ownership($database));
    }
}
