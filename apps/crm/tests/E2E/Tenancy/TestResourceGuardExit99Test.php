<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Tenancy;

use FlexChassis\Testing\DatabaseCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use FlexCrm\Tools\ProvisionSim\ProvisionSimTeardown;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Testing\UnsafeDatabaseTargetException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/CrossAccountAccountantE2eTest.php';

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
            'unallowlisted_db_url_host' => [
                'env' => array_replace($baseEnv, ['DB_URL' => 'pgsql://cp_worker@prod-db.internal/flexcrm_control']),
                'args' => [$accountId, '--confirm-db='.$validDb, '--json'],
            ],
            'non_account_database_kind' => [
                'env' => $baseEnv,
                'args' => [$accountId, '--confirm-db=flexcrm_test_'.$validRun.'_cp', '--json'],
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

        foreach (['local', 'staging', '', null] as $environment) {
            $env = $baseEnv;
            if ($environment === null) {
                unset($env['APP_ENV']);
            } else {
                $env['APP_ENV'] = $environment;
            }
            $cases['invalid_app_env_'.($environment ?? 'unset')] = [
                'env' => $env, 'args' => [$accountId, '--confirm-db='.$validDb, '--json'],
            ];
        }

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

        $values = ['APP_ENV' => 'testing', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1', 'FLEXCRM_TEST_RUN_ID' => $runId];
        $saved = [];
        foreach ($values as $key => $value) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null];
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
        }
        try {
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
        } finally {
            foreach ($saved as $key => [$process, $env]) {
                putenv($process === false ? $key : $key.'='.$process);
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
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
        $command = [PHP_BINARY, $root.'/tools/bin/provision-sim'];
        $runOut = $this->runCli([...$command, 'run', 'solo_basic', '--json']);
        self::assertSame(0, $runOut['exit_code'], $runOut['stdout'].' '.$runOut['stderr']);
        $provisioned = json_decode($runOut['stdout'], true, flags: JSON_THROW_ON_ERROR);
        $account = $provisioned['accounts'][0];
        $accountId = $account['account_id'];
        $dbName = $account['db_name'];

        $app = ProvisionSimTeardown::bootControlPlane($root);
        $cpDb = $app->make('db')->connection('control_plane');
        $record = ProvisionSimTeardown::account($cpDb, $accountId);
        $guard = TestGuardConfig::forPrefix('flexcrm');
        ProvisionSimTeardown::clusterHost($app, $cpDb, $guard, $record->cluster_id);
        $cloner = $app->make(TenantDatabaseCloner::class);
        $adminPdo = $cloner->management($record->cluster_id);
        ProvisionSimTeardown::assertPhysicalCluster($cloner, $adminPdo, $record);

        $commentQuery = $adminPdo->prepare("SELECT oid::text, pg_catalog.shobj_description(oid, 'pg_database') AS comment
            FROM pg_catalog.pg_database WHERE datname = ?");
        $commentQuery->execute([$dbName]);
        $saved = $commentQuery->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($saved);
        $quotedDb = '"'.$dbName.'"';
        $setComment = static function (?string $comment) use ($adminPdo, $quotedDb): void {
            $adminPdo->exec("COMMENT ON DATABASE {$quotedDb} IS ".($comment === null ? 'NULL' : $adminPdo->quote($comment)));
        };
        $setSim = static function (bool $sim) use ($cpDb, $accountId): void {
            $cpDb->table('provisioning.cp_accounts')->where('id', $accountId)->update(['is_sim_resource' => $sim]);
        };

        $cluster = $cpDb->table('provisioning.tenant_pg_clusters')->where('id', $record->cluster_id);
        $reservedCount = (int) $cluster->value('database_count');
        $baseEnv = $this->inheritBaseEnv($runId, $host);
        $confirm = '--confirm-db='.$dbName;
        $noDrop = function (string $label, array $env, ?string $confirmation, ?string $expectedComment = null)
            use ($root, $accountId, $dbName, $adminPdo, $commentQuery, $saved): void {
            $checkpoint = $this->logCheckpoint($adminPdo);
            $args = [$accountId, '--json'];
            if ($confirmation !== null) {
                $args[] = $confirmation;
            }
            $result = $this->runCliTeardown($root, $args, $env);
            self::assertSame(99, $result['exit_code'], $label.': '.$result['stdout'].' '.$result['stderr']);
            $commentQuery->execute([$dbName]);
            self::assertSame(['oid' => $saved['oid'], 'comment' => $expectedComment], $commentQuery->fetch(\PDO::FETCH_ASSOC), $label);
            self::assertDoesNotMatchRegularExpression('/\bDROP\s+DATABASE\b/i', $this->readLog($adminPdo, $checkpoint), $label);
        };

        $auditStart = null;
        try {
            $auditStart = $this->logCheckpoint($adminPdo);
            foreach (['local', 'staging', 'production', '', null] as $environment) {
                $env = $baseEnv;
                if ($environment === null) {
                    unset($env['APP_ENV']);
                } else {
                    $env['APP_ENV'] = $environment;
                }
                $noDrop('APP_ENV '.($environment ?? 'unset'), $env, $confirm, $saved['comment']);
            }
            $noDrop('unallowlisted host', array_replace($baseEnv, ['FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '10.255.255.254']), $confirm, $saved['comment']);

            // Match the comment to the subprocess run ID and leave only the database suffix mismatched.
            $otherRun = $runId === '00000000' ? '00000001' : '00000000';
            $otherComment = str_replace('flexcrm-test-run:'.$runId.':', 'flexcrm-test-run:'.$otherRun.':', $saved['comment']);
            $setComment($otherComment);
            $noDrop('invalid name suffix', array_replace($baseEnv, ['FLEXCRM_TEST_RUN_ID' => $otherRun]), $confirm, $otherComment);
            $setComment(null);
            $noDrop('missing ownership comment', $baseEnv, $confirm);
            $setComment($saved['comment']);

            $noDrop('missing confirmation', $baseEnv, null, $saved['comment']);
            $otherName = 'acc_'.($dbName === 'acc_0000000000000000_sim_'.$runId ? '0000000000000001' : '0000000000000000').'_sim_'.$runId;
            $noDrop('wrong confirmation', $baseEnv, '--confirm-db='.$otherName, $saved['comment']);

            $setSim(false);
            $noDrop('simulation flag false', $baseEnv, $confirm, $saved['comment']);
        } finally {
            if ($this->databaseExists($adminPdo, $dbName)) {
                $setComment($saved['comment']);
                $setSim(true);
                $checkpoint = $this->logCheckpoint($adminPdo);
                $drop = $this->runCliTeardown($root, [$accountId, $confirm, '--json'], $baseEnv);
                self::assertSame(0, $drop['exit_code'], $drop['stdout'].' '.$drop['stderr']);
                self::assertFalse($this->databaseExists($adminPdo, $dbName));
                self::assertSame($reservedCount - 1, (int) $cluster->value('database_count'));
                // Positive control proves the observer can see a DROP issued by the same subprocess.
                $pattern = '/\bDROP\s+DATABASE\b[^\r\n]*'.preg_quote($dbName, '/').'/i';
                $deadline = hrtime(true) + 2_000_000_000;
                do {
                    $log = $this->readLog($adminPdo, $checkpoint);
                    if (preg_match($pattern, $log) === 1) {
                        break;
                    }
                    usleep(20_000);
                } while (hrtime(true) < $deadline);
                self::assertSame(1, preg_match($pattern, $log), 'The DDL log did not record the positive-control DROP.');
                if ($auditStart !== null) {
                    self::assertSame(1, preg_match_all('/\bDROP\s+DATABASE\b/i', $this->readLog($adminPdo, $auditStart)),
                        'A negative subprocess emitted DROP DATABASE.');
                }
                $retry = $this->runCliTeardown($root, [$accountId, $confirm, '--json'], $baseEnv);
                self::assertSame(0, $retry['exit_code'], $retry['stdout'].' '.$retry['stderr']);
                self::assertTrue(json_decode($retry['stdout'], true, flags: JSON_THROW_ON_ERROR)['dropped']);
                self::assertSame($reservedCount - 1, (int) $cluster->value('database_count'));
            }
        }
    }

    private function logCheckpoint(\PDO $pdo): array
    {
        $row = $pdo->query("SELECT path, (pg_catalog.pg_stat_file(path)).size
            FROM pg_catalog.pg_current_logfile() AS logfile(path)")->fetch(\PDO::FETCH_ASSOC);
        self::assertIsString($row['path'] ?? null, 'The PostgreSQL fixture must expose its DDL statement log.');
        self::assertIsNumeric($row['size'] ?? null);

        return [$row['path'], (int) $row['size']];
    }

    private function readLog(\PDO $pdo, array $checkpoint): string
    {
        [$path, $offset] = $checkpoint;
        [$livePath, $size] = $this->logCheckpoint($pdo);
        self::assertSame($path, $livePath, 'The PostgreSQL log rotated during the guard assertion.');
        self::assertGreaterThanOrEqual($offset, $size);
        $read = $pdo->prepare('SELECT pg_catalog.pg_read_file(?, ?::bigint, ?::bigint)');
        $read->execute([$path, $offset, $size - $offset]);

        return (string) $read->fetchColumn();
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
        foreach (getenv() as $k => $v) {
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
