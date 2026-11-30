<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Orchestrates Expand/Backfill/Contract canary rolling fleet migrations across tenant DBs:
 *   `pending -> canary_1 (1%, 15m soak) -> canary_10 (10%, 30m soak) -> rolling_100 -> completed`.
 *
 * Enforces direct `:5432` connections (never PgBouncer), `lock_timeout = 2s` / `statement_timeout = 60s`,
 * SQLSTATE `55P03` rollback + Equal Jitter retry, IOPS concurrency throttling, SLO auto-pause (`paused`),
 * deterministic `schema_digest` drift verification, and <= 15s dormant JIT migration (`503 Retry-After: 5`).
 */
final class FleetMigrationRunner
{
    public const int DEFAULT_CANARY_1_SOAK_SECONDS = 900;   // 15 minutes
    public const int DEFAULT_CANARY_10_SOAK_SECONDS = 1800; // 30 minutes
    public const int DEFAULT_STATEMENT_TIMEOUT_MS = 60000;  // 60 seconds
    public const int DEFAULT_LOCK_TIMEOUT_MS = 2000;        // 2 seconds
    public const int DEFAULT_CONCURRENCY = 4;
    public const int DEFAULT_IOPS_BUDGET_PCT = 70;
    public const float MAX_ERROR_RATE = 0.01;               // > 1% auto-pause
    public const float MAX_LOCK_TIMEOUT_RATE = 0.05;        // > 5% auto-pause
    public const float MAX_P99_INCREASE_PCT = 30.0;         // > +30% auto-pause
    public const float MAX_STANDBY_LAG_SECONDS = 2.0;       // > 2s auto-pause
    public const int DORMANT_JIT_BUDGET_SECONDS = 15;

    /** @var list<string> */
    private const array VALID_PHASES = ['expand', 'backfill', 'contract'];

    /**
     * Registers or returns an idempotent fleet migration record in `provisioning.cp_fleet_migrations`.
     *
     * @param  array{
     *     id?: string,
     *     max_concurrency_cell?: int,
     *     iops_budget_pct?: int,
     *     lock_timeout_ms?: int,
     *     stats_json?: array<string, mixed>
     * }  $options
     * @return array<string, mixed>
     */
    public function registerMigration(
        PDO $controlPdo,
        string $releaseTag,
        string $phase,
        int $templateVersion,
        string $targetSchemaDigestHex,
        array $options = [],
    ): array {
        if (trim($releaseTag) === '') {
            throw new InvalidArgumentException('Release tag must not be empty.');
        }
        if (!in_array($phase, self::VALID_PHASES, true)) {
            throw new InvalidArgumentException("Invalid fleet migration phase: {$phase}");
        }
        if ($templateVersion < 1) {
            throw new InvalidArgumentException("Template version must be >= 1; got {$templateVersion}.");
        }
        self::assertHex64($targetSchemaDigestHex);

        $concurrency = (int) ($options['max_concurrency_cell'] ?? self::DEFAULT_CONCURRENCY);
        $iopsBudget = (int) ($options['iops_budget_pct'] ?? self::DEFAULT_IOPS_BUDGET_PCT);
        $lockTimeoutMs = (int) ($options['lock_timeout_ms'] ?? self::DEFAULT_LOCK_TIMEOUT_MS);
        if ($concurrency < 1 || $concurrency > 16) {
            throw new InvalidArgumentException('max_concurrency_cell must be between 1 and 16.');
        }
        if ($iopsBudget < 10 || $iopsBudget > 95) {
            throw new InvalidArgumentException('iops_budget_pct must be between 10 and 95.');
        }
        if ($lockTimeoutMs < 500 || $lockTimeoutMs > 10000) {
            throw new InvalidArgumentException('lock_timeout_ms must be between 500 and 10000.');
        }

        $existing = $this->fetchMigration($controlPdo, $releaseTag);
        if ($existing !== null) {
            if (!hash_equals($existing['target_digest_hex'], $targetSchemaDigestHex)
                || (int) $existing['template_version'] !== $templateVersion
                || $existing['phase'] !== $phase) {
                throw new RuntimeException("Fleet migration {$releaseTag} already exists with a different target digest or template version.");
            }

            return $existing;
        }

        $id = $options['id'] ?? self::generateUuidV7();
        $stats = $options['stats_json'] ?? [];
        $encodedStats = json_encode($stats === [] ? (object) [] : $stats, JSON_THROW_ON_ERROR);

        $stmt = $controlPdo->prepare(<<<'SQL'
            INSERT INTO provisioning.cp_fleet_migrations (
                id, release_tag, phase, template_version, target_schema_digest,
                status, max_concurrency_cell, iops_budget_pct, lock_timeout_ms, stats_json
            ) VALUES (
                ?, ?, ?, ?, pg_catalog.decode(?, 'hex'),
                'pending', ?, ?, ?, ?::jsonb
            )
            SQL);
        $stmt->execute([
            $id,
            $releaseTag,
            $phase,
            $templateVersion,
            $targetSchemaDigestHex,
            $concurrency,
            $iopsBudget,
            $lockTimeoutMs,
            $encodedStats,
        ]);

        $created = $this->fetchMigration($controlPdo, $releaseTag);
        if ($created === null) {
            throw new RuntimeException("Failed to load registered fleet migration {$releaseTag}.");
        }

        return $created;
    }

    /**
     * Advances a canary fleet migration by one wave/step, applying soak windows, IOPS throttling,
     * lock-timeout Equal Jitter retries, deterministic `schema_digest` verification, and SLO auto-pause.
     *
     * @param  callable(array<string, mixed>): PDO  $directConnector  Opens direct :5432 *_migrator PDO for target route
     * @param  callable(PDO, array<string, mixed>): void  $migrator  Executes DDL on target tenant PDO
     * @param  callable(PDO): string  $digestHexCalculator  Computes 64-hex schema_digest on target tenant PDO
     * @param  (callable(string, array<string, mixed>): array<string, mixed>)|null  $healthProvider
     * @param  array{
     *     now?: DateTimeImmutable,
     *     canary_1_soak_seconds?: int,
     *     canary_10_soak_seconds?: int,
     *     max_lock_retries?: int,
     *     initial_backoff_ms?: int,
     *     max_backoff_ms?: int,
     *     statement_timeout_ms?: int,
     *     jitter_wait?: callable(int): void,
     *     jitter_rand?: callable(int, int): int
     * }  $options
     * @return array<string, mixed>
     */
    public function advance(
        PDO $controlPdo,
        string $releaseTag,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        ?callable $healthProvider = null,
        array $options = [],
    ): array {
        $migration = $this->fetchMigration($controlPdo, $releaseTag);
        if ($migration === null) {
            throw new RuntimeException("Unknown fleet migration release tag: {$releaseTag}");
        }

        $status = (string) $migration['status'];
        if (in_array($status, ['paused', 'aborted', 'completed'], true)) {
            return [
                'release_tag' => $releaseTag,
                'status' => $status,
                'halted' => true,
                'processed' => 0,
                'synced' => 0,
                'failed' => 0,
                'drift_detected' => 0,
                'effective_concurrency' => 0,
                'stats' => $migration['stats'],
            ];
        }

        $now = $options['now'] ?? new DateTimeImmutable();
        $stats = $migration['stats'];
        $canary1Soak = (int) ($options['canary_1_soak_seconds'] ?? self::DEFAULT_CANARY_1_SOAK_SECONDS);
        $canary10Soak = (int) ($options['canary_10_soak_seconds'] ?? self::DEFAULT_CANARY_10_SOAK_SECONDS);

        $preHealth = $healthProvider !== null ? $healthProvider($status, $stats) : [];
        $preBreach = self::detectSloBreach($preHealth, $stats);
        if ($preBreach !== null) {
            return $this->pauseMigration($controlPdo, $migration, $preBreach, $preHealth, $now);
        }

        // Enforce soak timer before graduating canary_1 -> canary_10 or canary_10 -> rolling_100.
        $nextWave = $this->resolveNextWave($status, $stats, $now, $canary1Soak, $canary10Soak);
        if ($nextWave === null) {
            return [
                'release_tag' => $releaseTag,
                'status' => $status,
                'waiting_soak' => true,
                'processed' => 0,
                'synced' => 0,
                'failed' => 0,
                'drift_detected' => 0,
                'effective_concurrency' => 0,
                'stats' => $stats,
            ];
        }

        $routes = $this->loadEligibleAccounts($controlPdo);
        $totalActive = count($routes);
        $targetTotal = match ($nextWave) {
            'canary_1' => $totalActive === 0 ? 0 : max(1, (int) ceil($totalActive * 0.01)),
            'canary_10' => $totalActive === 0 ? 0 : max(1, (int) ceil($totalActive * 0.10)),
            'rolling_100' => $totalActive,
        };

        $alreadySynced = array_values(array_filter(
            $routes,
            static fn (array $r): bool => $r['state_status'] === 'synced'
                && $r['applied_release_tag'] === $releaseTag
                && !$r['drift_detected'],
        ));
        $remaining = array_values(array_filter(
            $routes,
            static fn (array $r): bool => !($r['state_status'] === 'synced'
                && $r['applied_release_tag'] === $releaseTag
                && !$r['drift_detected']),
        ));

        $needed = max(0, $targetTotal - count($alreadySynced));
        $batch = array_slice($remaining, 0, $needed);

        $maxConcurrency = (int) $migration['max_concurrency_cell'];
        $iopsBudgetPct = (int) $migration['iops_budget_pct'];
        $waveHealth = $healthProvider !== null ? $healthProvider($nextWave, $stats) : $preHealth;
        $iopsPct = (float) ($waveHealth['iops_pct'] ?? 0.0);
        $effectiveConcurrency = $iopsPct > $iopsBudgetPct ? 1 : $maxConcurrency;

        $stats['effective_concurrency'] = $effectiveConcurrency;
        $stats['iops_throttled'] = $iopsPct > $iopsBudgetPct;
        $stats['waves'][$nextWave]['started_at'] = $stats['waves'][$nextWave]['started_at'] ?? $now->format(DATE_ATOM);

        $this->updateMigrationStatus($controlPdo, $migration['id'], $nextWave, $stats);

        $processed = 0;
        $synced = 0;
        $failed = 0;
        $driftDetected = 0;
        $lockExhausted = 0;

        foreach (array_chunk($batch, $effectiveConcurrency) as $chunk) {
            foreach ($chunk as $target) {
                $processed++;
                $outcome = $this->migrateSingleTarget(
                    $controlPdo,
                    $migration,
                    $target,
                    $directConnector,
                    $migrator,
                    $digestHexCalculator,
                    $options,
                );
                if ($outcome['synced']) {
                    $synced++;
                } else {
                    $failed++;
                    if ($outcome['drift_detected']) {
                        $driftDetected++;
                    }
                    if ($outcome['lock_exhausted']) {
                        $lockExhausted++;
                    }
                }
            }
        }

        $totalAttempted = (int) ($stats['total_processed'] ?? 0) + $processed;
        $totalFailed = (int) ($stats['total_failed'] ?? 0) + $failed;
        $totalLockExhausted = (int) ($stats['total_lock_exhausted'] ?? 0) + $lockExhausted;
        $stats['total_processed'] = $totalAttempted;
        $stats['total_synced'] = (int) ($stats['total_synced'] ?? 0) + $synced;
        $stats['total_failed'] = $totalFailed;
        $stats['total_drift_detected'] = (int) ($stats['total_drift_detected'] ?? 0) + $driftDetected;
        $stats['total_lock_exhausted'] = $totalLockExhausted;
        $stats['error_rate'] = $totalAttempted > 0 ? $totalFailed / $totalAttempted : 0.0;
        $stats['lock_timeout_rate'] = $totalAttempted > 0 ? $totalLockExhausted / $totalAttempted : 0.0;
        $stats['waves'][$nextWave]['completed_at'] = $now->format(DATE_ATOM);
        $stats['waves'][$nextWave]['processed'] = $processed;
        $stats['waves'][$nextWave]['synced'] = $synced;
        $stats['waves'][$nextWave]['failed'] = $failed;

        $postHealth = $healthProvider !== null ? $healthProvider($nextWave, $stats) : $waveHealth;
        $postBreach = self::detectSloBreach($postHealth, $stats);
        if ($postBreach !== null) {
            return $this->pauseMigration(
                $controlPdo,
                array_replace($migration, ['status' => $nextWave]),
                $postBreach,
                $postHealth + ['stats' => $stats],
                $now,
                $stats,
            );
        }

        $finalStatus = $nextWave;
        $completedAt = null;
        if ($nextWave === 'rolling_100' && $failed === 0 && (count($alreadySynced) + $synced) >= $totalActive) {
            $finalStatus = 'completed';
            $completedAt = $now->format(DATE_ATOM);
        }

        $this->updateMigrationStatus($controlPdo, $migration['id'], $finalStatus, $stats, $completedAt);

        return [
            'release_tag' => $releaseTag,
            'status' => $finalStatus,
            'halted' => false,
            'waiting_soak' => false,
            'processed' => $processed,
            'synced' => $synced,
            'failed' => $failed,
            'drift_detected' => $driftDetected,
            'effective_concurrency' => $effectiveConcurrency,
            'stats' => $stats,
        ];
    }

    /**
     * Resumes a paused fleet migration cleanly back to its pre-pause wave.
     *
     * @return array<string, mixed>
     */
    public function resume(PDO $controlPdo, string $releaseTag): array
    {
        $migration = $this->fetchMigration($controlPdo, $releaseTag);
        if ($migration === null || $migration['status'] !== 'paused') {
            throw new RuntimeException("Fleet migration {$releaseTag} is not paused.");
        }
        $stats = $migration['stats'];
        $resumeTo = (string) ($stats['paused_from_status'] ?? 'pending');
        if (!in_array($resumeTo, ['pending', 'canary_1', 'canary_10', 'rolling_100'], true)) {
            $resumeTo = 'pending';
        }
        unset($stats['pause_reason']);
        $this->updateMigrationStatus($controlPdo, $migration['id'], $resumeTo, $stats);

        return ['release_tag' => $releaseTag, 'status' => $resumeTo];
    }

    /**
     * Executes just-in-time migration for a `dormant_behind` account within a strict <= 15s budget,
     * returning HTTP 503 (`Retry-After: 5`) if the budget is exceeded or lock contention prevents completion.
     *
     * @param  callable(array<string, mixed>): PDO  $directConnector
     * @param  callable(PDO, array<string, mixed>): void  $migrator
     * @param  callable(PDO): string  $digestHexCalculator
     * @param  (callable(): float)|null  $monotonicClockSeconds
     * @return array{account_id: string, status: string, http_status: int, retry_after?: int, migrated: bool}
     */
    public function migrateDormantJustInTime(
        PDO $controlPdo,
        string $accountId,
        string $releaseTag,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        int $budgetSeconds = self::DORMANT_JIT_BUDGET_SECONDS,
        ?callable $monotonicClockSeconds = null,
    ): array {
        if ($budgetSeconds < 1 || $budgetSeconds > self::DORMANT_JIT_BUDGET_SECONDS) {
            throw new InvalidArgumentException('Dormant JIT migration budget must be between 1 and 15 seconds.');
        }

        $clock = $monotonicClockSeconds ?? static fn (): float => hrtime(true) / 1_000_000_000.0;
        $started = $clock();

        $migration = $this->fetchMigration($controlPdo, $releaseTag);
        if ($migration === null) {
            throw new RuntimeException("Unknown fleet migration release tag: {$releaseTag}");
        }

        $stmt = $controlPdo->prepare(<<<'SQL'
            SELECT r.account_id, r.cluster_id, r.database_name, r.incarnation, r.direct_dsn_ref,
                   coalesce(s.status, 'dormant_behind') AS state_status,
                   coalesce(s.applied_release_tag, '') AS applied_release_tag,
                   coalesce(s.drift_detected, false) AS drift_detected
              FROM provisioning.cp_control_routes r
              LEFT JOIN provisioning.cp_schema_states s ON s.account_id = r.account_id
             WHERE r.account_id = ?
            SQL);
        $stmt->execute([$accountId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($target)) {
            throw new RuntimeException("Account route not found for JIT migration: {$accountId}");
        }

        if ($target['state_status'] === 'synced'
            && $target['applied_release_tag'] === $releaseTag
            && !self::asBool($target['drift_detected'])) {
            return ['account_id' => $accountId, 'status' => 'synced', 'http_status' => 200, 'migrated' => false];
        }

        $targetRow = [
            'account_id' => (string) $target['account_id'],
            'cluster_id' => (string) $target['cluster_id'],
            'database_name' => (string) $target['database_name'],
            'incarnation' => (string) $target['incarnation'],
            'direct_dsn_ref' => (string) $target['direct_dsn_ref'],
            'state_status' => (string) $target['state_status'],
            'applied_release_tag' => (string) $target['applied_release_tag'],
            'drift_detected' => self::asBool($target['drift_detected']),
        ];
        self::assertDirectRoute($targetRow);

        try {
            $outcome = $this->migrateSingleTarget(
                $controlPdo,
                $migration,
                $targetRow,
                $directConnector,
                $migrator,
                $digestHexCalculator,
                ['max_lock_retries' => 0, 'statement_timeout_ms' => $budgetSeconds * 1000],
            );
        } catch (Throwable) {
            $outcome = ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => true];
        }

        $elapsed = $clock() - $started;
        if (!$outcome['synced'] || $elapsed > (float) $budgetSeconds) {
            $this->markDormantBehind($controlPdo, $accountId);

            return [
                'account_id' => $accountId,
                'status' => 'dormant_behind',
                'http_status' => 503,
                'retry_after' => 5,
                'migrated' => false,
            ];
        }

        return [
            'account_id' => $accountId,
            'status' => 'synced',
            'http_status' => 200,
            'migrated' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $migration
     * @param  array<string, mixed>  $target
     * @param  callable(array<string, mixed>): PDO  $directConnector
     * @param  callable(PDO, array<string, mixed>): void  $migrator
     * @param  callable(PDO): string  $digestHexCalculator
     * @param  array<string, mixed>  $options
     * @return array{synced: bool, drift_detected: bool, lock_exhausted: bool}
     */
    private function migrateSingleTarget(
        PDO $controlPdo,
        array $migration,
        array $target,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        array $options,
    ): array {
        self::assertDirectRoute($target);

        $accountId = (string) $target['account_id'];
        $databaseName = (string) $target['database_name'];
        $lockTimeoutMs = (int) $migration['lock_timeout_ms'];
        $statementTimeoutMs = (int) ($options['statement_timeout_ms'] ?? self::DEFAULT_STATEMENT_TIMEOUT_MS);
        $maxLockRetries = (int) ($options['max_lock_retries'] ?? 3);
        $initialBackoffMs = (int) ($options['initial_backoff_ms'] ?? 50);
        $maxBackoffMs = (int) ($options['max_backoff_ms'] ?? 1000);
        $jitterWait = $options['jitter_wait'] ?? static function (int $delayMs): void {
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        };
        $jitterRand = $options['jitter_rand'] ?? static fn (int $min, int $max): int => random_int($min, $max);

        $this->ensureSchemaStateRow($controlPdo, $target, $migration);

        $tenantPdo = $directConnector($target);
        $this->assertDirectPdoSession($tenantPdo, $databaseName);

        for ($attempt = 0; $attempt <= $maxLockRetries; $attempt++) {
            $startedTx = false;
            try {
                if (!$tenantPdo->inTransaction()) {
                    $tenantPdo->beginTransaction();
                    $startedTx = true;
                }
                $cfgStmt = $tenantPdo->prepare("SELECT pg_catalog.set_config('lock_timeout', ?, true), pg_catalog.set_config('statement_timeout', ?, true)");
                $cfgStmt->execute(["{$lockTimeoutMs}ms", "{$statementTimeoutMs}ms"]);

                $migrator($tenantPdo, $target);

                if ($startedTx && $tenantPdo->inTransaction()) {
                    $tenantPdo->commit();
                }

                $actualDigestHex = $digestHexCalculator($tenantPdo);
                self::assertHex64($actualDigestHex);
                $drift = !hash_equals((string) $migration['target_digest_hex'], $actualDigestHex);

                $this->recordTargetResult(
                    $controlPdo,
                    $accountId,
                    (int) $migration['template_version'],
                    (string) $migration['release_tag'],
                    (string) $target['incarnation'],
                    $actualDigestHex,
                    $drift,
                    $migration['id'],
                    $drift ? 'failed' : 'synced',
                );

                return ['synced' => !$drift, 'drift_detected' => $drift, 'lock_exhausted' => false];
            } catch (PDOException $error) {
                if ($tenantPdo->inTransaction()) {
                    $tenantPdo->rollBack();
                }
                $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
                if ($sqlState === '55P03') {
                    $this->incrementLockTimeoutRetry($controlPdo, $accountId);
                    if ($attempt < $maxLockRetries) {
                        $ceiling = min($maxBackoffMs, $initialBackoffMs * (1 << $attempt));
                        $half = intdiv($ceiling, 2);
                        $delay = $half + $jitterRand(0, max(0, $ceiling - $half));
                        $jitterWait($delay);
                        continue;
                    }
                    $this->markTargetFailed($controlPdo, $accountId, $migration['id']);

                    return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => true];
                }

                $this->markTargetFailed($controlPdo, $accountId, $migration['id']);

                return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
            } catch (Throwable) {
                if ($tenantPdo->inTransaction()) {
                    $tenantPdo->rollBack();
                }
                $this->markTargetFailed($controlPdo, $accountId, $migration['id']);

                return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
            }
        }

        return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => true];
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function resolveNextWave(
        string $status,
        array $stats,
        DateTimeImmutable $now,
        int $canary1SoakSeconds,
        int $canary10SoakSeconds,
    ): ?string {
        if ($status === 'pending') {
            return 'canary_1';
        }
        if ($status === 'canary_1') {
            $completedAt = $stats['waves']['canary_1']['completed_at'] ?? null;
            if (is_string($completedAt) && ($now->getTimestamp() - (new DateTimeImmutable($completedAt))->getTimestamp()) < $canary1SoakSeconds) {
                return null;
            }

            return 'canary_10';
        }
        if ($status === 'canary_10') {
            $completedAt = $stats['waves']['canary_10']['completed_at'] ?? null;
            if (is_string($completedAt) && ($now->getTimestamp() - (new DateTimeImmutable($completedAt))->getTimestamp()) < $canary10SoakSeconds) {
                return null;
            }

            return 'rolling_100';
        }

        return $status === 'rolling_100' ? 'rolling_100' : null;
    }

    /**
     * @param  array<string, mixed>  $health
     * @param  array<string, mixed>  $stats
     */
    private static function detectSloBreach(array $health, array $stats): ?string
    {
        $errorRate = max((float) ($health['error_rate'] ?? 0.0), (float) ($stats['error_rate'] ?? 0.0));
        if ($errorRate > self::MAX_ERROR_RATE) {
            return sprintf('error_rate %.4f exceeds 0.01', $errorRate);
        }
        $lockRate = max((float) ($health['lock_timeout_rate'] ?? 0.0), (float) ($stats['lock_timeout_rate'] ?? 0.0));
        if ($lockRate > self::MAX_LOCK_TIMEOUT_RATE) {
            return sprintf('lock_timeout_rate %.4f exceeds 0.05', $lockRate);
        }
        $p99Delta = (float) ($health['p99_increase_pct'] ?? 0.0);
        if ($p99Delta > self::MAX_P99_INCREASE_PCT) {
            return sprintf('p99_increase_pct %.2f exceeds +30%%', $p99Delta);
        }
        $standbyLag = (float) ($health['standby_lag_seconds'] ?? 0.0);
        if ($standbyLag > self::MAX_STANDBY_LAG_SECONDS) {
            return sprintf('standby_lag_seconds %.2f exceeds 2.0s', $standbyLag);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $migration
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, mixed>|null  $statsOverride
     * @return array<string, mixed>
     */
    private function pauseMigration(
        PDO $controlPdo,
        array $migration,
        string $reason,
        array $telemetry,
        DateTimeImmutable $now,
        ?array $statsOverride = null,
    ): array {
        $stats = $statsOverride ?? $migration['stats'];
        $stats['paused_from_status'] = $migration['status'];
        $stats['pause_reason'] = $reason;
        $stats['paused_at'] = $now->format(DATE_ATOM);
        $stats['last_health'] = $telemetry;

        $this->updateMigrationStatus($controlPdo, $migration['id'], 'paused', $stats);

        return [
            'release_tag' => $migration['release_tag'],
            'status' => 'paused',
            'halted' => true,
            'pause_reason' => $reason,
            'processed' => (int) ($telemetry['stats']['total_processed'] ?? 0),
            'synced' => (int) ($telemetry['stats']['total_synced'] ?? 0),
            'failed' => (int) ($telemetry['stats']['total_failed'] ?? 0),
            'drift_detected' => (int) ($telemetry['stats']['total_drift_detected'] ?? 0),
            'effective_concurrency' => 0,
            'stats' => $stats,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchMigration(PDO $controlPdo, string $releaseTag): ?array
    {
        $stmt = $controlPdo->prepare(<<<'SQL'
            SELECT id, release_tag, phase, template_version,
                   pg_catalog.encode(target_schema_digest, 'hex') AS target_digest_hex,
                   status, max_concurrency_cell, iops_budget_pct, lock_timeout_ms,
                   stats_json::text AS stats_json_text
              FROM provisioning.cp_fleet_migrations
             WHERE release_tag = ?
            SQL);
        $stmt->execute([$releaseTag]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $stats = json_decode((string) ($row['stats_json_text'] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);
        $row['stats'] = is_array($stats) ? $stats : [];

        return $row;
    }

    /**
     * @return list<array{
     *     account_id: string,
     *     cluster_id: string,
     *     database_name: string,
     *     incarnation: string,
     *     direct_dsn_ref: string,
     *     state_status: string,
     *     applied_release_tag: string,
     *     drift_detected: bool
     * }>
     */
    private function loadEligibleAccounts(PDO $controlPdo): array
    {
        $rows = $controlPdo->query(<<<'SQL'
            SELECT r.account_id, r.cluster_id, r.database_name, r.incarnation, r.direct_dsn_ref,
                   coalesce(s.status, 'migrating') AS state_status,
                   coalesce(s.applied_release_tag, '') AS applied_release_tag,
                   coalesce(s.drift_detected, false) AS drift_detected
              FROM provisioning.cp_control_routes r
              LEFT JOIN provisioning.cp_schema_states s ON s.account_id = r.account_id
             WHERE r.route_state IN ('active', 'provisioning')
               AND coalesce(s.status, 'migrating') <> 'dormant_behind'
             ORDER BY r.account_id
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'account_id' => (string) $r['account_id'],
            'cluster_id' => (string) $r['cluster_id'],
            'database_name' => (string) $r['database_name'],
            'incarnation' => (string) $r['incarnation'],
            'direct_dsn_ref' => (string) $r['direct_dsn_ref'],
            'state_status' => (string) $r['state_status'],
            'applied_release_tag' => (string) $r['applied_release_tag'],
            'drift_detected' => self::asBool($r['drift_detected']),
        ], $rows);
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private static function assertDirectRoute(array $target): void
    {
        $directRef = (string) ($target['direct_dsn_ref'] ?? '');
        if ($directRef === '' || str_contains($directRef, '6432') || str_contains(strtolower($directRef), 'pgbouncer')) {
            throw new RuntimeException('FleetMigrationRunner strictly requires a direct :5432 endpoint (PgBouncer/pooler routes forbidden).');
        }
        $parsed = parse_url($directRef);
        if (is_array($parsed) && isset($parsed['port']) && (int) $parsed['port'] === 6432) {
            throw new RuntimeException('FleetMigrationRunner forbids pooled port 6432.');
        }
    }

    private function assertDirectPdoSession(PDO $tenantPdo, string $databaseName): void
    {
        $driver = (string) $tenantPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'pgsql') {
            return;
        }
        $row = $tenantPdo->query('SELECT pg_catalog.current_database() AS db, current_user AS role')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['db'] !== $databaseName) {
            throw new RuntimeException("Direct migration session database mismatch; expected {$databaseName}.");
        }
        $role = (string) $row['role'];
        if (!str_ends_with($role, '_migrator') && !in_array($role, ['cp_owner', 'flexcrm_dba'], true)) {
            $isSuper = $tenantPdo->query('SELECT rolsuper FROM pg_catalog.pg_roles WHERE rolname = current_user')->fetchColumn();
            if (!self::asBool($isSuper)) {
                throw new RuntimeException("Fleet migrations must run under *_migrator or DBA role; got {$role}.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $migration
     */
    private function ensureSchemaStateRow(PDO $controlPdo, array $target, array $migration): void
    {
        $stmt = $controlPdo->prepare(<<<'SQL'
            INSERT INTO provisioning.cp_schema_states (
                account_id, current_template_version, applied_release_tag, last_incarnation,
                schema_digest, drift_detected, last_migration_id, status
            ) VALUES (
                ?, ?, ?, ?, pg_catalog.decode(?, 'hex'), false, ?, 'migrating'
            )
            ON CONFLICT (account_id) DO UPDATE
                SET status = 'migrating',
                    last_migration_id = EXCLUDED.last_migration_id
            SQL);
        $stmt->execute([
            $target['account_id'],
            (int) $migration['template_version'],
            (string) $migration['release_tag'],
            (string) $target['incarnation'],
            str_repeat('0', 64),
            $migration['id'],
        ]);
    }

    private function incrementLockTimeoutRetry(PDO $controlPdo, string $accountId): void
    {
        $stmt = $controlPdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_schema_states
               SET lock_timeout_retries = lock_timeout_retries + 1
             WHERE account_id = ?
            SQL);
        $stmt->execute([$accountId]);
    }

    private function markTargetFailed(PDO $controlPdo, string $accountId, string $migrationId): void
    {
        $stmt = $controlPdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_schema_states
               SET status = 'failed',
                   last_migration_id = ?,
                   last_verified_at = CURRENT_TIMESTAMP
             WHERE account_id = ?
            SQL);
        $stmt->execute([$migrationId, $accountId]);
    }

    private function markDormantBehind(PDO $controlPdo, string $accountId): void
    {
        $stmt = $controlPdo->prepare("UPDATE provisioning.cp_schema_states SET status = 'dormant_behind' WHERE account_id = ?");
        $stmt->execute([$accountId]);
    }

    private function recordTargetResult(
        PDO $controlPdo,
        string $accountId,
        int $templateVersion,
        string $releaseTag,
        string $incarnation,
        string $digestHex,
        bool $driftDetected,
        string $migrationId,
        string $status,
    ): void {
        $stmt = $controlPdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_schema_states
               SET current_template_version = ?,
                   applied_release_tag = ?,
                   last_incarnation = ?,
                   schema_digest = pg_catalog.decode(?, 'hex'),
                   drift_detected = ?,
                   last_migration_id = ?,
                   status = ?,
                   last_migrated_at = CURRENT_TIMESTAMP,
                   last_verified_at = CURRENT_TIMESTAMP
             WHERE account_id = ?
            SQL);
        $stmt->execute([
            $templateVersion,
            $releaseTag,
            $incarnation,
            $digestHex,
            $driftDetected ? 'true' : 'false',
            $migrationId,
            $status,
            $accountId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $stats
     */
    private function updateMigrationStatus(
        PDO $controlPdo,
        string $migrationId,
        string $status,
        array $stats,
        ?string $completedAt = null,
    ): void {
        $encoded = json_encode($stats === [] ? (object) [] : $stats, JSON_THROW_ON_ERROR);
        $stmt = $controlPdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET status = ?,
                   stats_json = ?::jsonb,
                   updated_at = CURRENT_TIMESTAMP,
                   completed_at = COALESCE(?, completed_at)
             WHERE id = ?
            SQL);
        $stmt->execute([$status, $encoded, $completedAt, $migrationId]);
    }

    private static function assertHex64(string $hex): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $hex) !== 1) {
            throw new InvalidArgumentException("Expected 64-char hex schema_digest; got {$hex}.");
        }
    }

    private static function asBool(mixed $value): bool
    {
        return in_array($value, [true, 't', 1, '1'], true);
    }

    private static function generateUuidV7(): string
    {
        $ms = (int) floor(microtime(true) * 1000.0);
        $bytes = random_bytes(16);
        $bytes[0] = chr(($ms >> 40) & 0xff);
        $bytes[1] = chr(($ms >> 32) & 0xff);
        $bytes[2] = chr(($ms >> 24) & 0xff);
        $bytes[3] = chr(($ms >> 16) & 0xff);
        $bytes[4] = chr(($ms >> 8) & 0xff);
        $bytes[5] = chr($ms & 0xff);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
