<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Tenancy;

use FlexChassis\Testing\DatabaseCatalog;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Testing\UnsafeDatabaseTargetException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/testing/tests/bootstrap.php';

/**
 * Verifies all 6 conjunctive TestResourceGuard + teardown safety factors
 * abort with exit code 99 before executing any DROP DATABASE SQL.
 */
final class TestResourceGuardExit99Test extends TestCase
{
    #[Group('unit')]
    public function test_pre_db_conjunctive_guard_factors_exit_99(): void
    {
        $root = dirname(__DIR__, 5);
        $validRun = 'a1b2c3d4';
        $accountId = '0194f3a0-0000-7000-8000-000000000001';
        $validDb = 'acc_0194f3a000007000_sim_'.$validRun;

        $baseEnv = [
            'APP_ENV' => 'testing',
            'DB_USERNAME' => 'cp_worker',
            'DB_PASSWORD' => 'irrelevant',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_DATABASE' => 'flexcrm_control',
            'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1,localhost',
            'FLEXCRM_TEST_RUN_ID' => $validRun,
        ];

        $cases = [
            'invalid_app_env_production' => [
                'env' => array_replace($baseEnv, ['APP_ENV' => 'production']),
                'args' => [$accountId, '--confirm-db='.$validDb, '--json'],
            ],
            'unallowlisted_db_host' => [
                'env' => array_replace($baseEnv, ['DB_HOST' => 'prod-db.internal']),
                'args' => [$accountId, '--confirm-db='.$validDb, '--json'],
            ],
            'non_conforming_run_id_mismatch' => [
                'env' => array_replace($baseEnv, ['FLEXCRM_TEST_RUN_ID' => 'deadbeef']),
                'args' => [$accountId, '--confirm-db='.$validDb, '--json'],
            ],
            'missing_confirm_db_flag' => [
                'env' => $baseEnv,
                'args' => [$accountId, '--json'],
            ],
            'mismatched_non_sim_db_name' => [
                'env' => $baseEnv,
                'args' => [$accountId, '--confirm-db=flexcrm_prod_main', '--json'],
            ],
            'default_postgres_db_username_forbidden' => [
                'env' => array_replace($baseEnv, ['DB_USERNAME' => 'postgres']),
                'args' => [$accountId, '--confirm-db='.$validDb, '--json'],
            ],
        ];

        foreach ($cases as $label => $case) {
            $result = $this->runCliTeardown($root, $case['args'], $case['env']);
            self::assertSame(
                UnsafeDatabaseTargetException::EXIT_CODE,
                $result['exit_code'],
                sprintf('Case "%s" failed to abort with exit 99. Output: %s / %s', $label, $result['stdout'], $result['stderr']),
            );
        }
    }

    #[Group('unit')]
    public function test_catalog_guard_rejects_missing_or_mismatched_pg_shdescription(): void
    {
        $runId = 'a1b2c3d4';
        $dbName = 'acc_0194f3a000007000_sim_'.$runId;
        $config = TestGuardConfig::forPrefix('flexcrm');

        putenv('APP_ENV=testing');
        $_ENV['APP_ENV'] = 'testing';
        putenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS=127.0.0.1');
        putenv('FLEXCRM_TEST_RUN_ID='.$runId);

        foreach ([null, 'wrong-prefix:'.$runId.':kind=account:pid=1', 'flexcrm-test-run:00000000:kind=account:pid=1'] as $badComment) {
            $catalog = new class($badComment) implements DatabaseCatalog {
                public function __construct(private readonly ?string $comment) {}

                public function host(): string
                {
                    return '127.0.0.1';
                }

                public function ownership(string $database): ?array
                {
                    return ['oid' => 16384, 'comment' => $this->comment];
                }
            };

            $guard = new TestResourceGuard($config, $catalog);
            try {
                $guard->assertOwnedDestructiveTarget($dbName);
                self::fail(sprintf('Expected UnsafeDatabaseTargetException for pg_shdescription "%s".', (string) $badComment));
            } catch (UnsafeDatabaseTargetException $e) {
                self::assertSame(UnsafeDatabaseTargetException::EXIT_CODE, $e->getCode());
            }
        }
    }

    #[Group('pg-integration')]
    #[Group('e2e')]
    public function test_all_six_conjunctive_factors_exit_99_and_leave_live_db_intact(): void
    {
        $root = dirname(__DIR__, 5);
        $runId = $this->requireEnv('FLEXCRM_TEST_RUN_ID');
        $host = $this->requireEnv('DB_HOST');
        $port = getenv('DB_PORT') ?: '5432';
        $maintDb = getenv('TEST_PGMAINTENANCE_DB') ?: $this->requireEnv('DB_DATABASE');
        $adminUser = getenv('TEST_PGUSERNAME') ?: $this->requireEnv('DB_USERNAME');
        $adminPass = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');

        $runOut = $this->runCli([$root.'/tools/bin/provision-sim', 'run', 'solo_basic', '--json']);
        self::assertSame(0, $runOut['exit_code'], $runOut['stderr']);
        $provisioned = json_decode($runOut['stdout'], true, flags: JSON_THROW_ON_ERROR);
        $account = $provisioned['accounts'][0];
        $accountId = (string) $account['account_id'];
        $dbName = (string) $account['db_name'];

        $adminPdo = (new PostgresAdmin($host, $port, $maintDb, $adminUser, $adminPass))->catalog()->connection();
        $cpPdo = new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $this->requireEnv('DB_DATABASE')),
            $this->requireEnv('DB_USERNAME'),
            getenv('DB_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );

        $origComment = (string) $adminPdo->query('SELECT pg_catalog.shobj_description(oid, \'pg_database\') FROM pg_catalog.pg_database WHERE datname = '.$adminPdo->quote($dbName))->fetchColumn();
        $quotedDb = '"'.str_replace('"', '""', $dbName).'"';

        try {
            $baseEnv = $this->inheritBaseEnv($runId, $host);

            // 1. APP_ENV != testing
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--confirm-db='.$dbName, '--json'], array_replace($baseEnv, ['APP_ENV' => 'production']))['exit_code']);
            self::assertTrue($this->databaseExists($adminPdo, $dbName));

            // 2. Host outside allowlist
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--confirm-db='.$dbName, '--json'], array_replace($baseEnv, ['FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '10.255.255.254']))['exit_code']);
            self::assertTrue($this->databaseExists($adminPdo, $dbName));

            // 3. Mismatched FLEXCRM_TEST_RUN_ID
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--confirm-db='.$dbName, '--json'], array_replace($baseEnv, ['FLEXCRM_TEST_RUN_ID' => '00000000']))['exit_code']);
            self::assertTrue($this->databaseExists($adminPdo, $dbName));

            // 4. Missing / wrong --confirm-db
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--json'], $baseEnv)['exit_code']);
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--confirm-db=acc_0000000000000000_sim_'.$runId, '--json'], $baseEnv)['exit_code']);
            self::assertTrue($this->databaseExists($adminPdo, $dbName));

            // 5. Missing pg_shdescription
            $adminPdo->exec("COMMENT ON DATABASE {$quotedDb} IS NULL");
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--confirm-db='.$dbName, '--json'], $baseEnv)['exit_code']);
            self::assertTrue($this->databaseExists($adminPdo, $dbName));
            $adminPdo->exec("COMMENT ON DATABASE {$quotedDb} IS ".$adminPdo->quote($origComment));

            // 6. cp_accounts.is_sim_resource = false
            $cpPdo->prepare('UPDATE provisioning.cp_accounts SET is_sim_resource = false WHERE id = ?')->execute([$accountId]);
            self::assertSame(99, $this->runCliTeardown($root, [$accountId, '--confirm-db='.$dbName, '--json'], $baseEnv)['exit_code']);
            self::assertTrue($this->databaseExists($adminPdo, $dbName));
            $cpPdo->prepare('UPDATE provisioning.cp_accounts SET is_sim_resource = true WHERE id = ?')->execute([$accountId]);
        } finally {
            if ($this->databaseExists($adminPdo, $dbName)) {
                $adminPdo->exec("COMMENT ON DATABASE {$quotedDb} IS ".$adminPdo->quote($origComment));
                $cpPdo->prepare('UPDATE provisioning.cp_accounts SET is_sim_resource = true WHERE id = ?')->execute([$accountId]);
                $drop = $this->runCliTeardown($root, [$accountId, '--confirm-db='.$dbName, '--json'], $this->inheritBaseEnv($runId, $host));
                self::assertSame(0, $drop['exit_code'], $drop['stderr']);
                self::assertFalse($this->databaseExists($adminPdo, $dbName));
            }
        }
    }

    private function databaseExists(\PDO $pdo, string $dbName): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM pg_catalog.pg_database WHERE datname = ?');
        $stmt->execute([$dbName]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function runCliTeardown(string $root, array $args, array $env): array
    {
        return $this->runCli(array_merge([PHP_BINARY, $root.'/tools/bin/provision-sim', 'teardown'], $args), $env);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>|null  $env
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function runCli(array $command, ?array $env = null): array
    {
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return ['exit_code' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function requireEnv(string $name): string
    {
        $val = getenv($name);
        if (!is_string($val) || trim($val) === '') {
            self::fail(sprintf('Required PG integration environment variable "%s" is not set.', $name));
        }

        return trim($val);
    }

    /**
     * @return array<string, string>
     */
    private function inheritBaseEnv(string $runId, string $host): array
    {
        $vars = [];
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $vars[$k] = $v;
            }
        }

        return array_replace($vars, [
            'APP_ENV' => 'testing',
            'DB_HOST' => $host,
            'FLEXCRM_TEST_RUN_ID' => $runId,
            'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => getenv('FLEXCRM_TEST_ALLOWED_DB_HOSTS') ?: $host,
        ]);
    }
}
