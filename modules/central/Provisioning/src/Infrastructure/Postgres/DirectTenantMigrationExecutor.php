<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTargetPort;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final readonly class DirectTenantMigrationExecutor implements TenantMigrationTargetPort
{
    public function __construct(private FleetMigrationRepositoryPort $repository) {}

    public function migrateTarget(
        object $controlConnection,
        array $migration,
        array $target,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        array $options,
    ): array {
        FleetMigrationWave::assertDirectRoute($target);

        $accountId = (string) $target['account_id'];
        $databaseName = (string) $target['database_name'];
        $lockTimeoutMs = min(FleetMigrationWave::DEFAULT_LOCK_TIMEOUT_MS, (int) $migration['lock_timeout_ms']);
        $statementTimeoutMs = (int) ($options['statement_timeout_ms'] ?? FleetMigrationWave::DEFAULT_STATEMENT_TIMEOUT_MS);
        $maxLockRetries = (int) ($options['max_lock_retries'] ?? 3);
        $initialBackoffMs = (int) ($options['initial_backoff_ms'] ?? 50);
        $maxBackoffMs = (int) ($options['max_backoff_ms'] ?? 1000);
        $jitterWait = $options['jitter_wait'] ?? static function (int $delayMs): void {
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        };
        $jitterRand = $options['jitter_rand'] ?? static fn (int $min, int $max): int => random_int($min, $max);

        $jit = isset($options['deadline']);
        $current = $this->repository->loadAccount($controlConnection, $accountId);
        if ($current === null || $current['route_state'] !== 'active'
            || $target['incarnation'] !== $current['incarnation']
            || $target['database_name'] !== $current['database_name']
            || $target['direct_dsn_ref'] !== $current['direct_dsn_ref']
            || $target['cluster_id'] !== $current['cluster_id']
            || ($jit && $current['state_status'] !== 'dormant_behind')
            || (!$jit && $current['state_status'] === 'dormant_behind')) {
            return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
        }
        if (FleetMigrationWave::isSynced($current, $migration['release_tag'])) {
            return ['synced' => true, 'drift_detected' => false, 'lock_exhausted' => false];
        }

        if (!$jit) {
            $this->repository->ensureSchemaStateRow($controlConnection, $target, $migration);
        }

        try {
            $tenantPdo = $directConnector($target, $jit ? self::remainingMilliseconds($options) : null);
            $this->assertDirectPdoSession($tenantPdo, $databaseName, $options['migrator_role'] ?? 'crm_core_migrator');
            if ($tenantPdo->inTransaction()) {
                throw new RuntimeException('Fleet migrations require a fresh direct session.');
            }
        } catch (Throwable) {
            if (!$jit) {
                $this->repository->markTargetFailed($controlConnection, $accountId, $migration['id']);
            }

            return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
        }

        for ($attempt = 0; $attempt <= $maxLockRetries; $attempt++) {
            try {
                $tenantPdo->beginTransaction();
                $timeout = min($statementTimeoutMs, self::remainingMilliseconds($options));
                $cfgStmt = $tenantPdo->prepare(<<<'SQL'
                    SELECT pg_catalog.set_config('lock_timeout', ?, true),
                           pg_catalog.set_config('statement_timeout', ?, true),
                           pg_catalog.set_config('transaction_timeout', ?, true)
                    SQL);
                $cfgStmt->execute([min($lockTimeoutMs, $timeout).'ms', $timeout.'ms', $timeout.'ms']);

                if (!$tenantPdo->query('SELECT pg_catalog.pg_try_advisory_xact_lock(6051, 23)')->fetchColumn()) {
                    $contention = new PDOException('A fleet migration is already running on this database.');
                    $contention->errorInfo = ['55P03'];
                    throw $contention;
                }
                $migrator($tenantPdo, $target + ['release_tag' => $migration['release_tag'], 'phase' => $migration['phase']]);
                if (!$tenantPdo->inTransaction()) {
                    throw new RuntimeException('Fleet release hooks must leave the migration transaction open.');
                }
                self::remainingMilliseconds($options);

                $actualDigestHex = $digestHexCalculator($tenantPdo);
                FleetMigrationWave::assertHex64($actualDigestHex);
                $drift = !hash_equals((string) $migration['target_digest_hex'], $actualDigestHex);
                self::remainingMilliseconds($options);
                if ($drift) {
                    $tenantPdo->rollBack();
                } elseif ($jit) {
                    $latestMigration = $this->repository->fetchMigration($controlConnection, (string) $migration['release_tag']);
                    if (!is_array($latestMigration)
                        || !in_array($latestMigration['status'], FleetMigrationWave::ACTIVE_JIT_STATUSES, true)) {
                        $tenantPdo->rollBack();

                        return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
                    }
                    $tenantPdo->commit();
                } else {
                    $tenantPdo->commit();
                }
            } catch (PDOException $error) {
                self::rollbackTenant($tenantPdo);
                $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
                if ($sqlState === '55P03') {
                    $this->repository->incrementLockTimeoutRetry($controlConnection, $accountId);
                    if ($attempt < $maxLockRetries) {
                        $ceiling = min($maxBackoffMs, $initialBackoffMs * (1 << $attempt));
                        $half = intdiv($ceiling, 2);
                        $jitterWait($half + $jitterRand(0, max(0, $ceiling - $half)));
                        continue;
                    }
                    if (!$jit) {
                        $this->repository->markTargetFailed($controlConnection, $accountId, $migration['id']);
                    }

                    return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => true];
                }
                if (!$jit) {
                    $this->repository->markTargetFailed($controlConnection, $accountId, $migration['id']);
                }

                return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
            } catch (Throwable) {
                self::rollbackTenant($tenantPdo);
                if (!$jit) {
                    $this->repository->markTargetFailed($controlConnection, $accountId, $migration['id']);
                }

                return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
            }

            $recorded = $this->repository->recordTargetResult(
                $controlConnection,
                $target,
                (int) $migration['template_version'],
                (string) $migration['release_tag'],
                (string) $target['incarnation'],
                $actualDigestHex,
                $drift,
                $migration['id'],
                $drift ? ($jit ? 'dormant_behind' : 'failed') : 'synced',
            );

            return ['synced' => !$drift && $recorded, 'drift_detected' => $drift, 'lock_exhausted' => false];
        }

        return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => true];
    }

    private function assertDirectPdoSession(PDO $tenantPdo, string $databaseName, string $expectedRole): void
    {
        if (!in_array($expectedRole, ClusterRoleCatalog::TENANT_MIGRATOR_ROLES, true)
            || $tenantPdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new RuntimeException('Fleet migrations require a PostgreSQL tenant-cell migrator session.');
        }
        $row = $tenantPdo->query(<<<'SQL'
            SELECT pg_catalog.current_database() AS db, current_user AS role, session_user AS login,
                   pg_catalog.inet_server_port() AS port,
                   pg_catalog.current_setting('server_version_num')::integer / 10000 AS major,
                   r.rolsuper OR r.rolbypassrls OR r.rolcreaterole OR r.rolcreatedb OR r.rolreplication AS elevated
              FROM pg_catalog.pg_roles r WHERE r.rolname = current_user
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['db'] !== $databaseName || $row['role'] !== $expectedRole
            || $row['login'] !== $expectedRole || (int) $row['port'] !== 5432 || (int) $row['major'] !== 19
            || ClusterRoleCatalog::asBool($row['elevated'])) {
            throw new RuntimeException("Direct PG19 :5432 session must authenticate as {$expectedRole} on {$databaseName}.");
        }
    }

    private static function rollbackTenant(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (PDOException) {
            // PostgreSQL terminates the session when transaction_timeout expires.
        }
    }

    /** @param array<string, mixed> $options */
    private static function remainingMilliseconds(array $options): int
    {
        if (!isset($options['deadline'])) {
            return PHP_INT_MAX;
        }
        $remaining = (int) floor(($options['deadline'] - ($options['clock'])()) * 1000);
        if ($remaining <= 0) {
            throw new RuntimeException('Dormant migration deadline exceeded.');
        }

        return $remaining;
    }
}
