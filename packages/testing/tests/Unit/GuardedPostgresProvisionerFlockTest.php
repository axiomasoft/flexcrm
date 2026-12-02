<?php

declare(strict_types=1);

namespace FlexChassis\Testing\Tests;

use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresCatalog;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Mandatory regression suite for S09:
 * - GuardedPostgresProvisioner serializes provisioning via flock(LOCK_EX) inside a 0700 locksDirectory()
 *   owned by posix_geteuid(), with ZERO SQL advisory lock/unlock calls.
 */
final class GuardedPostgresProvisionerFlockTest extends TestCase
{
    public function testProvisionerUsesFlockIn0700DirectoryWithZeroPgAdvisoryLockSql(): void
    {
        $config = TestGuardConfig::forPrefix('unit');
        putenv($config->runIdEnvVar.'=1234abcd');
        putenv($config->allowedDbHostsEnvVar.'=127.0.0.1');

        $tmpRoot = sys_get_temp_dir().'/prov-flock-'.bin2hex(random_bytes(8));
        mkdir($tmpRoot, 0700);

        $dbName = 'acc_0123456789abcdef_sim_1234abcd';
        $pid = (int) getmypid();
        $expectedTag = $config->ownershipTag('1234abcd', 'account', $pid);
        $commented = false;
        $allSql = [];
        $observedNonBlockingLockInsideCreate = null;

        $journal = new TestRunJournal($config, $tmpRoot);
        $locksDir = $journal->locksDirectory();
        $expectedLockFile = $locksDir.'/'.hash('sha256', "127.0.0.1\0unit\0".$dbName).'.lock';

        $ownerStmt = $this->createStub(PDOStatement::class);
        $ownerStmt->method('execute')->willReturn(true);
        $ownerStmt->method('fetch')->willReturnCallback(static function () use (&$commented, $expectedTag): array {
            return ['oid' => 777, 'comment' => $commented ? $expectedTag : null];
        });

        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('quote')->willReturnCallback(static fn (string $v): string => "'".str_replace("'", "''", $v)."'");
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$allSql, $ownerStmt): PDOStatement {
            $allSql[] = $sql;

            return $ownerStmt;
        });
        $pdo->method('exec')->willReturnCallback(
            static function (string $sql) use (&$allSql, &$commented, &$observedNonBlockingLockInsideCreate, $expectedLockFile): int {
                $allSql[] = $sql;
                if (str_starts_with($sql, 'CREATE DATABASE')) {
                    $probe = fopen($expectedLockFile, 'rb');
                    if (is_resource($probe)) {
                        $observedNonBlockingLockInsideCreate = flock($probe, LOCK_EX | LOCK_NB);
                        if ($observedNonBlockingLockInsideCreate) {
                            flock($probe, LOCK_UN);
                        }
                        fclose($probe);
                    }
                }
                if (str_starts_with($sql, 'COMMENT ON DATABASE')) {
                    $commented = true;
                }

                return 0;
            },
        );

        $provisioner = new GuardedPostgresProvisioner(
            $config,
            new PostgresCatalog('127.0.0.1', static fn (): PDO => $pdo),
            $journal,
        );

        try {
            $dirStat = lstat($locksDir);
            self::assertIsArray($dirStat);
            self::assertSame(0040000, $dirStat['mode'] & 0170077, 'locksDirectory() must be a 0700 directory.');
            self::assertSame(posix_geteuid(), $dirStat['uid']);

            $provisioner->create($dbName);
            self::assertFileExists($expectedLockFile);
            self::assertFalse(
                $observedNonBlockingLockInsideCreate,
                'Expected exclusive flock(LOCK_EX) to be held on lock file while CREATE DATABASE executes.',
            );

            // After create() returns, the lock MUST be released.
            $afterProbe = fopen($expectedLockFile, 'rb');
            self::assertIsResource($afterProbe);
            self::assertTrue(flock($afterProbe, LOCK_EX | LOCK_NB), 'Expected flock to be unlocked after create().');
            flock($afterProbe, LOCK_UN);
            fclose($afterProbe);

            $provisioner->drop($dbName, $dbName);

            foreach ($allSql as $sql) {
                self::assertStringNotContainsStringIgnoringCase('advisory_lock', $sql);
                self::assertStringNotContainsStringIgnoringCase('advisory_unlock', $sql);
                self::assertStringNotContainsStringIgnoringCase('hashtextextended', $sql);
            }
        } finally {
            putenv($config->runIdEnvVar);
            putenv($config->allowedDbHostsEnvVar);
            $journalPath = $journal->path('1234abcd');
            $journalDir = dirname($journalPath);
            foreach (glob($locksDir.'/*.lock') ?: [] as $f) {
                unlink($f);
            }
            if (is_dir($locksDir)) {
                rmdir($locksDir);
            }
            if (is_file($journalPath)) {
                unlink($journalPath);
            }
            if (is_dir($journalDir)) {
                rmdir($journalDir);
            }
            if (is_dir($tmpRoot)) {
                rmdir($tmpRoot);
            }
        }
    }
}
