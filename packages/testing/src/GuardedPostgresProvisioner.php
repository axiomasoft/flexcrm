<?php

declare(strict_types=1);

namespace FlexChassis\Testing;

use PDO;
use RuntimeException;
use Throwable;

final class GuardedPostgresProvisioner
{
    /** @var array<string, int> */
    private array $owned = [];

    private bool $cleanupRegistered = false;

    public function __construct(
        private readonly TestGuardConfig $config,
        private readonly PostgresCatalog $catalog,
        private readonly TestRunJournal $journal,
    ) {}

    public function create(string $database, string $template = 'template0'): void
    {
        $this->config->assertEnvironmentAndHost($this->catalog->host());
        $run = $this->config->runId();
        $kind = $this->config->kind($database, $run);
        $ownedTemplate = !in_array($template, ['template0', 'template1'], true);
        if ($ownedTemplate && ($database === $template || $this->config->kind($template, $run) !== 'template')) {
            throw new UnsafeDatabaseTargetException('Clone source must be a separate test template.');
        }
        $pid = getmypid();
        if ($pid === false || $pid < 1) {
            throw new RuntimeException('Cannot identify the test process.');
        }

        $this->registerCleanup();
        $previousMask = [];
        if (!pcntl_sigprocmask(SIG_BLOCK, [SIGINT, SIGTERM], $previousMask)) {
            throw new RuntimeException('Cannot defer cleanup signals during PostgreSQL provisioning.');
        }
        try {
            $create = function (PDO $pdo) use ($database, $template, $run, $kind, $pid, $ownedTemplate): void {
                if ($ownedTemplate) {
                    (new TestResourceGuard($this->config, $this->catalog))->assertOwnedDestructiveTarget($template);
                }
                $tag = $pdo->quote($this->config->ownershipTag($run, $kind, $pid));
                if ($tag === false) {
                    throw new RuntimeException('Cannot quote the database ownership tag.');
                }
                $target = self::identifier($database);
                // A durable intent also covers a crash after COMMENT and before the result record.
                $this->journal->append($run, $database, 0, $pid, $this->catalog->host());
                $this->execute($pdo, 'CREATE DATABASE '.$target.' WITH TEMPLATE '.self::identifier($template));
                $this->execute($pdo, 'COMMENT ON DATABASE '.$target.' IS '.$tag);
                $ownership = (new TestResourceGuard($this->config, $this->catalog))->assertOwnedDestructiveTarget($database);
                $this->owned[$database] = $ownership['oid'];
                $this->journal->append($run, $database, $ownership['oid'], $pid, $this->catalog->host());
                if ($kind === 'template') {
                    $this->execute($pdo, 'ALTER DATABASE '.$target.' IS_TEMPLATE true');
                }
            };
            if ($ownedTemplate) {
                $locks = [$database, $template];
                sort($locks, SORT_STRING);
                $this->locked($locks[0], fn () => $this->locked($locks[1], $create));
            } else {
                $this->locked($database, $create);
            }
        } finally {
            /** @var list<int> $restoreMask */
            $restoreMask = is_array($previousMask) ? array_values(array_filter($previousMask, is_int(...))) : [];
            if (!pcntl_sigprocmask(SIG_SETMASK, $restoreMask)) {
                throw new RuntimeException('Cannot restore the test process signal mask.');
            }
        }
    }

    public function drop(string $database, ?string $confirmation = null): void
    {
        TestResourceGuard::assertConfirmed($database, $confirmation);
        $this->dropOwned($database);
    }

    /** @internal Used by lifecycle cleanup after validating journal and owner liveness. */
    public function reap(string $database, string $runId, int $oid, int $pid, int $createdAt, string $owner, string $host, int $olderThan, bool $dryRun): bool
    {
        $this->config->assertEnvironmentAndHost($this->catalog->host());
        if ($olderThan < 7200 || $createdAt <= 0 || time() - $createdAt <= $olderThan
            || $host !== $this->catalog->host() || $owner !== TestRunJournal::localOwner() || $pid < 2
            || posix_kill($pid, 0) || posix_get_last_error() !== 3 /* ESRCH */) {
            return false;
        }

        $guard = new TestResourceGuard($this->config, $this->catalog, $runId);
        try {
            $entry = $guard->assertOwnedDestructiveTarget($database);
        } catch (UnsafeDatabaseTargetException $failure) {
            if ($failure->getPrevious() !== null) {
                throw $failure;
            }
            return false;
        }
        if (($oid !== 0 && $entry['oid'] !== $oid) || $entry['pid'] !== $pid) {
            return false;
        }
        if (!$dryRun) {
            $this->dropOwned($database, $runId, $entry['oid'], $pid);
        }
        return true;
    }

    private function dropOwned(string $database, ?string $runId = null, ?int $oid = null, ?int $pid = null): void
    {
        $guard = new TestResourceGuard($this->config, $this->catalog, $runId);
        $expected = $guard->assertOwnedDestructiveTarget($database);
        $oid ??= $expected['oid'];
        $pid ??= $expected['pid'];
        $this->locked($database, function (PDO $pdo) use ($guard, $database, $oid, $pid): void {
            $entry = $guard->assertOwnedDestructiveTarget($database);
            if ($oid !== $entry['oid'] || $pid !== $entry['pid']) {
                throw new UnsafeDatabaseTargetException('Database identity changed during teardown.');
            }
            $target = self::identifier($database);
            if ($entry['kind'] === 'template') {
                $this->execute($pdo, 'ALTER DATABASE '.$target.' IS_TEMPLATE false');
            }
            $this->execute($pdo, 'DROP DATABASE '.$target.' WITH (FORCE)');
            unset($this->owned[$database]);
        });
    }

    private function registerCleanup(): void
    {
        if ($this->cleanupRegistered) {
            return;
        }
        $this->cleanupRegistered = true;
        register_shutdown_function(function (): void {
            foreach (array_reverse($this->owned, true) as $database => $oid) {
                try {
                    $this->dropOwned($database, oid: $oid, pid: getmypid() ?: null);
                } catch (Throwable $failure) {
                    error_log('Test database cleanup failed: '.$failure->getMessage());
                }
            }
        });
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            if (!pcntl_signal($signal, static function (int $received): never { exit(128 + $received); })) {
                throw new RuntimeException('Could not install test cleanup signal handler.');
            }
        }
    }

    /** @param callable(PDO): void $work */
    private function locked(string $database, callable $work): void
    {
        $pdo = $this->catalog->pdo();
        if ($pdo->inTransaction()) {
            throw new UnsafeDatabaseTargetException('Test database provisioning requires an idle PostgreSQL connection.');
        }
        $lock = $pdo->prepare('SELECT pg_catalog.pg_advisory_lock(pg_catalog.hashtextextended(?, 0))');
        if ($lock === false || !$lock->execute([$this->config->prefix.':'.$database])) {
            throw new RuntimeException('Could not acquire test database lock.');
        }
        $lock->closeCursor();
        $failed = false;
        try {
            $work($pdo);
        } catch (\Throwable $e) {
            $failed = true;
            throw $e;
        } finally {
            try {
                $unlock = $pdo->prepare('SELECT pg_catalog.pg_advisory_unlock(pg_catalog.hashtextextended(?, 0))');
                if ($unlock === false || !$unlock->execute([$this->config->prefix.':'.$database])
                    || filter_var($unlock->fetchColumn(), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== true) {
                    if (!$failed) {
                        throw new RuntimeException('Could not release test database lock.');
                    }
                }
            } catch (\Throwable $unlockError) {
                if (!$failed) {
                    throw $unlockError;
                }
            }
        }
    }

    private static function identifier(string $value): string
    {
        if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $value) !== 1) {
            throw new UnsafeDatabaseTargetException('Invalid PostgreSQL database identifier.');
        }
        return '"'.$value.'"';
    }

    private function execute(PDO $pdo, string $sql): void
    {
        if ($pdo->exec($sql) === false) {
            throw new RuntimeException('PostgreSQL database provisioning statement failed.');
        }
    }
}
