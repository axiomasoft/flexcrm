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

    /** @var list<string> */
    private const array TENANT_MIGRATOR_ROLES = [
        'crm_core_migrator',
        'office_files_migrator',
        'comms_social_migrator',
        'ai_gateway_migrator',
    ];

    private const int CLAIM_SECONDS = 300;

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
        unset($stats['_claim'], $stats['_claim_until']);
        $encodedStats = json_encode($stats === [] ? (object) [] : $stats, JSON_THROW_ON_ERROR);

        $stmt = $controlPdo->prepare(<<<'SQL'
            INSERT INTO provisioning.cp_fleet_migrations (
                id, release_tag, phase, template_version, target_schema_digest,
                status, max_concurrency_cell, iops_budget_pct, lock_timeout_ms, stats_json
            ) VALUES (
                ?, ?, ?, ?, pg_catalog.decode(?, 'hex'),
                'pending', ?, ?, ?, ?::jsonb
            ) ON CONFLICT (release_tag) DO NOTHING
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
        if ($created === null || !hash_equals($created['target_digest_hex'], $targetSchemaDigestHex)
            || (int) $created['template_version'] !== $templateVersion || $created['phase'] !== $phase) {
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
     *     jitter_rand?: callable(int, int): int,
     *     dispatch?: callable(array, string): array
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
        $migration = $this->fetchMigration($controlPdo, $releaseTag)
            ?? throw new RuntimeException("Unknown fleet migration release tag: {$releaseTag}");
        $status = $migration['status'];
        $idle = [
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
        if (in_array($status, ['paused', 'aborted', 'completed'], true)) {
            return $idle;
        }
        $claim = $this->claim($controlPdo, $migration);
        if ($claim === null) {
            return $idle + ['busy' => true];
        }

        $safeToRelease = true;
        try {
            $migration = $this->fetchMigration($controlPdo, $releaseTag);
            $status = $migration['status'];
            $stats = $migration['stats'];
            $now = $options['now'] ?? new DateTimeImmutable();
            $health = $healthProvider ?? static fn (): array => [];
            $observation = $health($status, $stats);
            $breach = self::detectSloBreach($observation, $stats);
            if ($breach !== null) {
                return $this->pauseMigration($controlPdo, $migration, $breach, $observation, $now, $stats, $claim);
            }

            $wave = $this->resolveNextWave(
                $status,
                $stats,
                $now,
                $options['canary_1_soak_seconds'] ?? self::DEFAULT_CANARY_1_SOAK_SECONDS,
                $options['canary_10_soak_seconds'] ?? self::DEFAULT_CANARY_10_SOAK_SECONDS,
            );
            if ($wave === null) {
                return array_replace($idle, ['status' => $status, 'stats' => $stats, 'waiting_soak' => true, 'halted' => false]);
            }

            $targets = array_column($this->loadEligibleAccounts($controlPdo), null, 'account_id');
            if (!isset($stats['waves'][$wave]['accounts'])) {
                $quota = (int) ceil(count($targets) * match ($wave) {
                    'canary_1' => 0.01,
                    'canary_10' => 0.10,
                    'rolling_100' => 1.0,
                });
                $remaining = array_filter($targets, static fn (array $target): bool => !self::isSynced($target, $releaseTag));
                $needed = max(0, $quota - count($targets) + count($remaining));
                $stats['waves'][$wave] = [
                    'started_at' => $now->format(DATE_ATOM),
                    'accounts' => array_slice(array_keys($remaining), 0, $needed),
                ];
            }

            $remaining = [];
            foreach ($stats['waves'][$wave]['accounts'] as $accountId) {
                $target = $targets[$accountId] ?? null;
                if ($target !== null && !self::isSynced($target, $releaseTag)) {
                    $remaining[] = $target;
                }
            }

            $migration['status'] = $wave;
            $this->updateMigrationStatus($controlPdo, $migration['id'], $wave, $stats, claim: $claim);
            $summary = ['processed' => 0, 'synced' => 0, 'failed' => 0, 'drift_detected' => 0, 'lock_exhausted' => 0];
            $failedThisTick = false;
            $dispatch = $options['dispatch'] ?? null;
            do {
                $observation = $health($wave, $stats);
                $breach = self::detectSloBreach($observation, $stats);
                if ($breach !== null) {
                    return array_replace($this->pauseMigration(
                        $controlPdo, $migration, $breach, $observation, $options['now'] ?? new DateTimeImmutable(), $stats, $claim,
                    ), $summary);
                }

                $throttled = (float) ($observation['iops_pct'] ?? 0.0) > (int) $migration['iops_budget_pct'];
                $concurrency = $throttled || $dispatch === null ? 1 : min(self::DEFAULT_CONCURRENCY, (int) $migration['max_concurrency_cell']);
                $stats['effective_concurrency'] = $concurrency;
                $stats['iops_throttled'] = $throttled;
                if ($remaining === []) {
                    break;
                }

                $batch = array_splice($remaining, 0, $concurrency);
                $this->updateMigrationStatus($controlPdo, $migration['id'], $wave, $stats, claim: $claim);
                if ($dispatch === null) {
                    $outcomes = [$this->migrateSingleTarget($controlPdo, $migration, $batch[0], $directConnector, $migrator, $digestHexCalculator, $options)];
                } else {
                    // A failed dispatcher may still have workers running. Let the claim expire in that case.
                    $safeToRelease = false;
                    $outcomes = $dispatch($batch, $claim);
                    $safeToRelease = true;
                }
                if (count($outcomes) !== count($batch)) {
                    throw new RuntimeException('Fleet dispatcher returned an incomplete batch.');
                }
                foreach ($outcomes as $outcome) {
                    $counts = [
                        'processed' => 1,
                        'synced' => (int) $outcome['synced'],
                        'failed' => (int) !$outcome['synced'],
                        'drift_detected' => (int) $outcome['drift_detected'],
                        'lock_exhausted' => (int) $outcome['lock_exhausted'],
                    ];
                    foreach ($counts as $key => $count) {
                        $summary[$key] += $count;
                        $stats['total_'.$key] = ($stats['total_'.$key] ?? 0) + $count;
                        $stats['health_window'][$key] = ($stats['health_window'][$key] ?? 0) + $count;
                        $stats['waves'][$wave][$key] = ($stats['waves'][$wave][$key] ?? 0) + $count;
                    }
                    $failedThisTick = $failedThisTick || !$outcome['synced'];
                }
                $window = $stats['health_window'];
                $stats['error_rate'] = $window['failed'] / $window['processed'];
                $stats['lock_timeout_rate'] = $window['lock_exhausted'] / $window['processed'];
                $this->updateMigrationStatus($controlPdo, $migration['id'], $wave, $stats, claim: $claim);
            } while (true);

            $completedAt = null;
            $finalStatus = $wave;
            if (!$failedThisTick) {
                $finishedAt = ($options['now'] ?? new DateTimeImmutable())->format(DATE_ATOM);
                $stats['waves'][$wave]['completed_at'] = $finishedAt;
                if ($wave === 'rolling_100') {
                    // Include active accounts added or replaced during the wave in the next tick.
                    $unsynced = array_filter($this->loadEligibleAccounts($controlPdo), static fn (array $target): bool => !self::isSynced($target, $releaseTag));
                    if ($unsynced === []) {
                        $finalStatus = 'completed';
                        $completedAt = $finishedAt;
                    } else {
                        unset($stats['waves'][$wave]['completed_at']);
                        $stats['waves'][$wave]['accounts'] = array_column($unsynced, 'account_id');
                    }
                }
            }
            $this->updateMigrationStatus($controlPdo, $migration['id'], $finalStatus, $stats, $completedAt, $claim);

            return $summary + [
                'release_tag' => $releaseTag,
                'status' => $finalStatus,
                'halted' => false,
                'waiting_soak' => false,
                'effective_concurrency' => $concurrency,
                'stats' => $stats,
            ];
        } finally {
            if ($safeToRelease) {
                $this->releaseClaim($controlPdo, $migration['id'], $claim);
            }
        }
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
        $claim = $this->claim($controlPdo, $migration)
            ?? throw new RuntimeException("Fleet migration {$releaseTag} is already being updated.");
        try {
            unset($stats['pause_reason'], $stats['health_window'], $stats['error_rate'], $stats['lock_timeout_rate']);
            $this->updateMigrationStatus($controlPdo, $migration['id'], $resumeTo, $stats, claim: $claim);
        } finally {
            $this->releaseClaim($controlPdo, $migration['id'], $claim);
        }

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
        string $migratorRole = 'crm_core_migrator',
    ): array {
        if ($budgetSeconds < 1 || $budgetSeconds > self::DORMANT_JIT_BUDGET_SECONDS) {
            throw new InvalidArgumentException('Dormant JIT migration budget must be between 1 and 15 seconds.');
        }

        $clock = $monotonicClockSeconds ?? static fn (): float => hrtime(true) / 1_000_000_000.0;
        $deadline = $clock() + $budgetSeconds;
        $retry = [
            'account_id' => $accountId,
            'status' => 'dormant_behind',
            'http_status' => 503,
            'retry_after' => 5,
            'migrated' => false,
        ];

        $migration = $this->fetchMigration($controlPdo, $releaseTag)
            ?? throw new RuntimeException("Unknown fleet migration release tag: {$releaseTag}");
        if (!in_array($migration['status'], ['canary_1', 'canary_10', 'rolling_100', 'completed'], true)) {
            return $retry;
        }

        $target = $this->loadAccount($controlPdo, $accountId);
        if ($target === null || $target['route_state'] !== 'active') {
            return $retry;
        }
        $synced = ['account_id' => $accountId, 'status' => 'synced', 'http_status' => 200];
        if (self::isSynced($target, $releaseTag)) {
            return $synced + ['migrated' => false];
        }
        if ($target['state_status'] !== 'dormant_behind') {
            return $retry;
        }

        $outcome = $this->migrateSingleTarget(
            $controlPdo,
            $migration,
            $target,
            $directConnector,
            $migrator,
            $digestHexCalculator,
            [
                'max_lock_retries' => 0,
                'deadline' => $deadline,
                'clock' => $clock,
                'migrator_role' => $migratorRole,
            ],
        );

        return $outcome['synced'] ? $synced + ['migrated' => true] : $retry;
    }

    /** Executes one claimed wave target in a fresh worker process. */
    public function runClaimedTarget(
        PDO $controlPdo,
        string $releaseTag,
        string $claim,
        array $target,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        string $migratorRole,
    ): array {
        $migration = $this->fetchMigration($controlPdo, $releaseTag);
        if ($migration === null || ($migration['claim'] ?? null) !== $claim
            || !in_array($migration['status'], ['canary_1', 'canary_10', 'rolling_100'], true)
            || !in_array($target['account_id'], $migration['stats']['waves'][$migration['status']]['accounts'] ?? [], true)) {
            throw new RuntimeException('Fleet worker lost its wave claim.');
        }

        return $this->migrateSingleTarget(
            $controlPdo, $migration, $target, $directConnector, $migrator, $digestHexCalculator,
            ['migrator_role' => $migratorRole, 'max_lock_retries' => 3],
        );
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
        $lockTimeoutMs = min(self::DEFAULT_LOCK_TIMEOUT_MS, (int) $migration['lock_timeout_ms']);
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

        $jit = isset($options['deadline']);
        $current = $this->loadAccount($controlPdo, $accountId);
        if ($current === null || $current['route_state'] !== 'active'
            || $target['incarnation'] !== $current['incarnation']
            || $target['database_name'] !== $current['database_name']
            || $target['direct_dsn_ref'] !== $current['direct_dsn_ref']
            || $target['cluster_id'] !== $current['cluster_id']
            || ($jit && $current['state_status'] !== 'dormant_behind')
            || (!$jit && $current['state_status'] === 'dormant_behind')) {
            return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
        }
        if (self::isSynced($current, $migration['release_tag'])) {
            return ['synced' => true, 'drift_detected' => false, 'lock_exhausted' => false];
        }

        try {
            $tenantPdo = $directConnector($target, $jit ? self::remainingMilliseconds($options) : null);
            $this->assertDirectPdoSession($tenantPdo, $databaseName, $options['migrator_role'] ?? 'crm_core_migrator');
            if ($tenantPdo->inTransaction()) {
                throw new RuntimeException('Fleet migrations require a fresh direct session.');
            }
        } catch (Throwable) {
            return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
        }

        if (!$jit) {
            $this->ensureSchemaStateRow($controlPdo, $target, $migration);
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
                self::assertHex64($actualDigestHex);
                $drift = !hash_equals((string) $migration['target_digest_hex'], $actualDigestHex);
                self::remainingMilliseconds($options);
                if ($drift) {
                    $tenantPdo->rollBack();
                } elseif ($jit) {
                    $latestMigration = $this->fetchMigration($controlPdo, (string) $migration['release_tag']);
                    if (!is_array($latestMigration)
                        || !in_array($latestMigration['status'], ['canary_1', 'canary_10', 'rolling_100', 'completed'], true)) {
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
                    $this->incrementLockTimeoutRetry($controlPdo, $accountId);
                    if ($attempt < $maxLockRetries) {
                        $ceiling = min($maxBackoffMs, $initialBackoffMs * (1 << $attempt));
                        $half = intdiv($ceiling, 2);
                        $delay = $half + $jitterRand(0, max(0, $ceiling - $half));
                        $jitterWait($delay);
                        continue;
                    }
                    if (!$jit) {
                        $this->markTargetFailed($controlPdo, $accountId, $migration['id']);
                    }

                    return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => true];
                }

                if (!$jit) {
                    $this->markTargetFailed($controlPdo, $accountId, $migration['id']);
                }

                return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
            } catch (Throwable) {
                self::rollbackTenant($tenantPdo);
                if (!$jit) {
                    $this->markTargetFailed($controlPdo, $accountId, $migration['id']);
                }

                return ['synced' => false, 'drift_detected' => false, 'lock_exhausted' => false];
            }

            $recorded = $this->recordTargetResult(
                $controlPdo,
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
            if ($completedAt === null || !isset($stats['waves'][$status]['accounts'])) {
                return $status;
            }
            if (($now->getTimestamp() - (new DateTimeImmutable($completedAt))->getTimestamp()) < $canary1SoakSeconds) {
                return null;
            }

            return 'canary_10';
        }
        if ($status === 'canary_10') {
            $completedAt = $stats['waves']['canary_10']['completed_at'] ?? null;
            if ($completedAt === null || !isset($stats['waves'][$status]['accounts'])) {
                return $status;
            }
            if (($now->getTimestamp() - (new DateTimeImmutable($completedAt))->getTimestamp()) < $canary10SoakSeconds) {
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
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function pauseMigration(
        PDO $controlPdo,
        array $migration,
        string $reason,
        array $telemetry,
        DateTimeImmutable $now,
        array $stats,
        string $claim,
    ): array {
        $stats['paused_from_status'] = $migration['status'];
        $stats['pause_reason'] = $reason;
        $stats['paused_at'] = $now->format(DATE_ATOM);
        $stats['last_health'] = $telemetry;

        $this->updateMigrationStatus($controlPdo, $migration['id'], 'paused', $stats, claim: $claim);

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
                   (stats_json - '_claim' - '_claim_until')::text AS stats_json_text,
                   CASE WHEN (stats_json->>'_claim_until')::timestamptz > clock_timestamp()
                        THEN stats_json->>'_claim' END AS claim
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

    private const string ACCOUNT_QUERY = <<<'SQL'
        SELECT r.account_id, r.cluster_id, r.database_name, r.incarnation, r.direct_dsn_ref, r.route_state,
               s.status AS state_status, s.applied_release_tag, s.last_incarnation, s.drift_detected
          FROM provisioning.cp_control_routes r
          LEFT JOIN provisioning.cp_schema_states s ON s.account_id = r.account_id
        SQL;

    private function loadEligibleAccounts(PDO $controlPdo): array
    {
        return $controlPdo->query(self::ACCOUNT_QUERY."
             WHERE r.route_state = 'active' AND s.status IS DISTINCT FROM 'dormant_behind'
             ORDER BY r.account_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function loadAccount(PDO $controlPdo, string $accountId): ?array
    {
        $stmt = $controlPdo->prepare(self::ACCOUNT_QUERY.' WHERE r.account_id = ?');
        $stmt->execute([$accountId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($target) ? $target : null;
    }

    private static function isSynced(array $target, string $releaseTag): bool
    {
        return $target['state_status'] === 'synced'
            && $target['applied_release_tag'] === $releaseTag
            && $target['last_incarnation'] === $target['incarnation']
            && !self::asBool($target['drift_detected']);
    }

    private static function assertDirectRoute(array $target): void
    {
        $ref = (string) ($target['direct_dsn_ref'] ?? '');
        $parsed = parse_url($ref);
        if ($ref === '' || $parsed === false || (isset($parsed['port']) && $parsed['port'] !== 5432)) {
            throw new RuntimeException('Fleet migration requires a direct :5432 route reference.');
        }
    }

    private function assertDirectPdoSession(PDO $tenantPdo, string $databaseName, string $expectedRole): void
    {
        if (!in_array($expectedRole, self::TENANT_MIGRATOR_ROLES, true)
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
            || self::asBool($row['elevated'])) {
            throw new RuntimeException("Direct PG19 :5432 session must authenticate as {$expectedRole} on {$databaseName}.");
        }
    }

    private function claim(PDO $pdo, array $migration): ?string
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Fleet execution requires an autocommit control connection.');
        }
        $token = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET stats_json = stats_json || pg_catalog.jsonb_build_object(
                   '_claim', ?::text, '_claim_until', clock_timestamp() + ?::integer * interval '1 second')
             WHERE id = ? AND status = ?
               AND COALESCE((stats_json->>'_claim_until')::timestamptz <= clock_timestamp(), true)
               AND pg_catalog.pg_try_advisory_xact_lock(6051, pg_catalog.hashtext(id::text))
            RETURNING id
            SQL);
        $stmt->execute([$token, self::CLAIM_SECONDS, $migration['id'], $migration['status']]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false ? $token : null;
    }

    private function releaseClaim(PDO $pdo, string $migrationId, string $claim): void
    {
        $stmt = $pdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET stats_json = stats_json - '_claim' - '_claim_until'
             WHERE id = ? AND stats_json->>'_claim' = ?
            SQL);
        $stmt->execute([$migrationId, $claim]);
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

    private function recordTargetResult(
        PDO $controlPdo,
        array $target,
        int $templateVersion,
        string $releaseTag,
        string $incarnation,
        string $digestHex,
        bool $driftDetected,
        string $migrationId,
        string $status,
    ): bool {
        $stmt = $controlPdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_schema_states s
               SET current_template_version = ?,
                   applied_release_tag = ?,
                   last_incarnation = ?,
                   schema_digest = pg_catalog.decode(?, 'hex'),
                   drift_detected = ?,
                   last_migration_id = ?,
                   status = ?,
                   last_migrated_at = CURRENT_TIMESTAMP,
                   last_verified_at = CURRENT_TIMESTAMP
             WHERE s.account_id = ?
               AND (s.last_migration_id = ? OR s.status = 'dormant_behind')
               AND EXISTS (
                   SELECT 1 FROM provisioning.cp_control_routes r
                    WHERE r.account_id = s.account_id AND r.route_state = 'active'
                      AND r.cluster_id = ? AND r.database_name = ? AND r.incarnation = ? AND r.direct_dsn_ref = ?
               )
            RETURNING s.account_id
            SQL);
        $stmt->execute([
            $templateVersion,
            $releaseTag,
            $incarnation,
            $digestHex,
            $driftDetected ? 'true' : 'false',
            $migrationId,
            $status,
            $target['account_id'],
            $migrationId,
            $target['cluster_id'],
            $target['database_name'],
            $incarnation,
            $target['direct_dsn_ref'],
        ]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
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
        string $claim = '',
    ): void {
        $encoded = json_encode($stats === [] ? (object) [] : $stats, JSON_THROW_ON_ERROR);
        $stmt = $controlPdo->prepare(<<<'SQL'
            UPDATE provisioning.cp_fleet_migrations
               SET status = ?,
                   stats_json = ?::jsonb || pg_catalog.jsonb_build_object(
                       '_claim', ?::text, '_claim_until', clock_timestamp() + ?::integer * interval '1 second'),
                   updated_at = CURRENT_TIMESTAMP,
                   completed_at = COALESCE(?::timestamptz, completed_at)
             WHERE id = ? AND stats_json->>'_claim' = ?
               AND (stats_json->>'_claim_until')::timestamptz > clock_timestamp()
            RETURNING id
            SQL);
        $stmt->execute([$status, $encoded, $claim, self::CLAIM_SECONDS, $completedAt, $migrationId, $claim]);
        if ($stmt->fetch(PDO::FETCH_ASSOC) === false) {
            throw new RuntimeException('Fleet migration lost its execution claim.');
        }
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
