<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexChassis\Testing\UnsafeDatabaseTargetException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class TestReaperTest extends TestCase
{
    public function testAgeHostLivePidAndPhysicalOwnershipAllGateReaping(): void
    {
        $config = TestGuardConfig::forPrefix('unit');
        putenv($config->allowedDbHostsEnvVar.'=127.0.0.1');
        $process = proc_open([PHP_BINARY, '-r', 'exit(0);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $dead = proc_get_status($process)['pid'];
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);

        $tag = $config->ownershipTag('1234abcd', 'cp', $dead);
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn(['oid' => 423, 'comment' => $tag]);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::exactly(2))->method('prepare')->with(self::stringContains('pg_catalog.shobj_description'))->willReturn($statement);
        $pdo->expects(self::never())->method('exec');
        $reaper = new GuardedPostgresProvisioner($config, new PostgresCatalog('127.0.0.1', static fn (): PDO => $pdo), new TestRunJournal($config));
        $match = ['unit_test_1234abcd_cp', '1234abcd', 423, $dead, time() - 7500, TestRunJournal::localOwner(), '127.0.0.1', 7200, true];
        try {
            self::assertFalse($reaper->reap(...array_replace($match, [3 => getmypid()])));
            self::assertFalse($reaper->reap(...array_replace($match, [4 => time() - 10])));
            self::assertFalse($reaper->reap(...array_replace($match, [5 => 'other-process-namespace'])));
            self::assertFalse($reaper->reap(...array_replace($match, [6 => 'other-test-host'])));
            self::assertFalse($reaper->reap(...array_replace($match, [2 => 444])));
            self::assertTrue($reaper->reap(...$match));

            putenv($config->allowedDbHostsEnvVar.'=10.0.0.1');
            $this->expectException(UnsafeDatabaseTargetException::class);
            $this->expectExceptionCode(99);
            $reaper->reap(...$match);
        } finally {
            putenv($config->allowedDbHostsEnvVar);
        }
    }

    public function testProvisionerCreateStampsCommentWritesJournalAndTemplateDropRunsForceTeardown(): void
    {
        $config = TestGuardConfig::forPrefix('unit');
        putenv($config->runIdEnvVar.'=1234abcd');
        putenv($config->allowedDbHostsEnvVar.'=127.0.0.1');
        $tmpRoot = sys_get_temp_dir().'/reaper-prov-'.bin2hex(random_bytes(8));
        mkdir($tmpRoot, 0700);
        $executedSql = [];
        $templateName = 'unit_test_1234abcd_tpl_v1';
        $pid = getmypid();
        $expectedTag = $config->ownershipTag('1234abcd', 'template', $pid);
        $commented = false;

        $lockStmt = $this->createStub(PDOStatement::class);
        $lockStmt->method('execute')->willReturn(true);
        $lockStmt->method('closeCursor')->willReturn(true);
        $lockStmt->method('fetchColumn')->willReturn(true);

        $ownerStmt = $this->createStub(PDOStatement::class);
        $ownerStmt->method('execute')->willReturn(true);
        $ownerStmt->method('fetch')->willReturnCallback(static function () use (&$commented, $expectedTag): array {
            return ['oid' => 901, 'comment' => $commented ? $expectedTag : null];
        });

        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'".str_replace("'", "''", $v)."'");
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use ($lockStmt, $ownerStmt): PDOStatement {
            return str_contains($sql, 'shobj_description') ? $ownerStmt : $lockStmt;
        });
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$executedSql, &$commented): int {
            $executedSql[] = $sql;
            if (str_starts_with($sql, 'COMMENT ON DATABASE')) {
                $commented = true;
            }
            return 0;
        });

        $journal = new TestRunJournal($config, $tmpRoot);
        $provisioner = new GuardedPostgresProvisioner($config, new PostgresCatalog('127.0.0.1', static fn (): PDO => $pdo), $journal);
        try {
            $provisioner->create($templateName);
            self::assertSame([
                'CREATE DATABASE "unit_test_1234abcd_tpl_v1" WITH TEMPLATE "template0"',
                'COMMENT ON DATABASE "unit_test_1234abcd_tpl_v1" IS \''.$expectedTag.'\'',
                'ALTER DATABASE "unit_test_1234abcd_tpl_v1" IS_TEMPLATE true',
            ], $executedSql);

            $records = iterator_to_array($journal->entries(), preserve_keys: false);
            self::assertCount(2, $records);
            self::assertSame(0, $records[0]['oid']);
            self::assertSame(901, $records[1]['oid']);

            try {
                $provisioner->drop($templateName, 'wrong_confirmation');
                self::fail('Confirmation mismatch must fail with exit 99.');
            } catch (UnsafeDatabaseTargetException $failure) {
                self::assertSame(99, $failure->getCode());
            }

            $provisioner->drop($templateName, $templateName);
            self::assertSame([
                'ALTER DATABASE "unit_test_1234abcd_tpl_v1" IS_TEMPLATE false',
                'DROP DATABASE "unit_test_1234abcd_tpl_v1" WITH (FORCE)',
            ], array_slice($executedSql, -2));
        } finally {
            putenv($config->runIdEnvVar);
            putenv($config->allowedDbHostsEnvVar);
            $path = $journal->path('1234abcd');
            $journalDir = dirname($path);
            if (is_dir($journalDir.'/locks')) {
                foreach (glob($journalDir.'/locks/*.lock') ?: [] as $lockFile) {
                    unlink($lockFile);
                }
                rmdir($journalDir.'/locks');
            }
            if (is_file($path)) {
                unlink($path);
            }
            if (is_dir($journalDir)) {
                rmdir($journalDir);
            }
            rmdir($tmpRoot);
        }
    }

    public function testReaperCliEnforcesMinimumAgeAndExit99Guards(): void
    {
        $reaperBin = dirname(__DIR__, 4).'/tools/bin/test-reaper';

        [$statusInvalidArg] = $this->runCli([PHP_BINARY, $reaperBin, '--older-than=60m'], [
            'APP_ENV' => 'testing', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1', 'TEST_PGHOST' => '127.0.0.1',
        ]);
        self::assertSame(1, $statusInvalidArg);

        [$statusWrongEnv] = $this->runCli([PHP_BINARY, $reaperBin, '--older-than=120m', '--dry-run'], [
            'APP_ENV' => 'local', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1', 'TEST_PGHOST' => '127.0.0.1',
        ]);
        self::assertSame(99, $statusWrongEnv);

        [$statusBadHost] = $this->runCli([PHP_BINARY, $reaperBin, '--older-than=120m', '--dry-run'], [
            'APP_ENV' => 'testing', 'FLEXCRM_TEST_ALLOWED_DB_HOSTS' => '127.0.0.1', 'TEST_PGHOST' => 'prod-db.internal',
        ]);
        self::assertSame(99, $statusBadHost);
    }

    /** @param list<string> $cmd
     *  @param array<string, string> $env
     *  @return array{int, string}
     */
    private function runCli(array $cmd, array $env): array
    {
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_replace(getenv(), $env));
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $out];
    }
}
