<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pure domain rules for canary fleet migration waves, registration validation,
 * route verification, and per-wave progress tracking.
 */
final class FleetMigrationWave
{
    public const int DEFAULT_CANARY_1_SOAK_SECONDS = 900;
    public const int DEFAULT_CANARY_10_SOAK_SECONDS = 1800;
    public const int DEFAULT_STATEMENT_TIMEOUT_MS = 60000;
    public const int DEFAULT_LOCK_TIMEOUT_MS = 2000;
    public const int DEFAULT_CONCURRENCY = 4;
    public const int DEFAULT_IOPS_BUDGET_PCT = 70;
    public const int DORMANT_JIT_BUDGET_SECONDS = 15;

    /** @var list<string> */
    public const array VALID_PHASES = ['expand', 'backfill', 'contract'];

    /** @var list<string> */
    public const array ACTIVE_JIT_STATUSES = ['canary_1', 'canary_10', 'rolling_100', 'completed'];

    /** @var list<string> */
    public const array WAVE_STATUSES = ['canary_1', 'canary_10', 'rolling_100'];

    public static function validateRegistration(
        string $releaseTag,
        string $phase,
        int $templateVersion,
        string $targetSchemaDigestHex,
        int $concurrency,
        int $iopsBudget,
        int $lockTimeoutMs,
    ): void {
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
        if ($concurrency < 1 || $concurrency > 16) {
            throw new InvalidArgumentException('max_concurrency_cell must be between 1 and 16.');
        }
        if ($iopsBudget < 10 || $iopsBudget > 95) {
            throw new InvalidArgumentException('iops_budget_pct must be between 10 and 95.');
        }
        if ($lockTimeoutMs < 500 || $lockTimeoutMs > 10000) {
            throw new InvalidArgumentException('lock_timeout_ms must be between 500 and 10000.');
        }
    }

    /** @param array<string, mixed> $stats */
    public static function resolveNextWave(
        string $status,
        array $stats,
        DateTimeImmutable $now,
        int $canary1SoakSeconds,
        int $canary10SoakSeconds,
    ): ?string {
        if ($status === 'pending') {
            return 'canary_1';
        }
        if ($status === 'canary_1' || $status === 'canary_10') {
            $completedAt = $stats['waves'][$status]['completed_at'] ?? null;
            if ($completedAt === null || !isset($stats['waves'][$status]['accounts'])) {
                return $status;
            }
            $soak = $status === 'canary_1' ? $canary1SoakSeconds : $canary10SoakSeconds;
            if (($now->getTimestamp() - (new DateTimeImmutable($completedAt))->getTimestamp()) < $soak) {
                return null;
            }

            return $status === 'canary_1' ? 'canary_10' : 'rolling_100';
        }

        return $status === 'rolling_100' ? 'rolling_100' : null;
    }

    public static function waveRatio(string $wave): float
    {
        return match ($wave) {
            'canary_1' => 0.01,
            'canary_10' => 0.10,
            'rolling_100' => 1.0,
            default => throw new InvalidArgumentException("Unknown fleet migration wave: {$wave}"),
        };
    }

    /** @param array<string, mixed> $target */
    public static function isSynced(array $target, string $releaseTag): bool
    {
        return $target['state_status'] === 'synced'
            && $target['applied_release_tag'] === $releaseTag
            && $target['last_incarnation'] === $target['incarnation']
            && !ClusterRoleCatalog::asBool($target['drift_detected']);
    }

    /** @param array<string, mixed> $target */
    public static function assertDirectRoute(array $target): void
    {
        $ref = (string) ($target['direct_dsn_ref'] ?? '');
        $parsed = parse_url($ref);
        if ($ref === '' || $parsed === false || (isset($parsed['port']) && $parsed['port'] !== 5432)) {
            throw new RuntimeException('Fleet migration requires a direct :5432 route reference.');
        }
    }

    public static function assertHex64(string $hex): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $hex) !== 1) {
            throw new InvalidArgumentException("Expected 64-char hex schema_digest; got {$hex}.");
        }
    }

    /**
     * @param  array<string, mixed>  $stats
     * @param  array<string, int>  $summary
     * @param  list<array{synced: bool, drift_detected: bool, lock_exhausted: bool}>  $outcomes
     */
    public static function recordBatchOutcomes(array &$stats, array &$summary, string $wave, array $outcomes): bool
    {
        $failed = false;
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
            $failed = $failed || !$outcome['synced'];
        }
        $window = $stats['health_window'];
        $stats['error_rate'] = $window['failed'] / $window['processed'];
        $stats['lock_timeout_rate'] = $window['lock_exhausted'] / $window['processed'];

        return $failed;
    }

    /** @param array<string, mixed> $stats @return array<string, mixed> */
    public static function idleResult(string $releaseTag, string $status, array $stats): array
    {
        return [
            'release_tag' => $releaseTag, 'status' => $status, 'halted' => true,
            'processed' => 0, 'synced' => 0, 'failed' => 0, 'drift_detected' => 0,
            'effective_concurrency' => 0, 'stats' => $stats,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $eligibleAccounts
     * @param  array<string, mixed>  $stats
     * @return list<array<string, mixed>>
     */
    public static function selectWaveTargets(
        array $eligibleAccounts,
        string $wave,
        string $releaseTag,
        DateTimeImmutable $now,
        array &$stats,
    ): array {
        $targets = array_column($eligibleAccounts, null, 'account_id');
        if (!isset($stats['waves'][$wave]['accounts'])) {
            $quota = (int) ceil(count($targets) * self::waveRatio($wave));
            $unsynced = array_filter($targets, static fn (array $target): bool => !self::isSynced($target, $releaseTag));
            $needed = max(0, $quota - count($targets) + count($unsynced));
            $stats['waves'][$wave] = ['started_at' => $now->format(DATE_ATOM), 'accounts' => array_slice(array_keys($unsynced), 0, $needed)];
        }
        $remaining = [];
        foreach ($stats['waves'][$wave]['accounts'] as $accountId) {
            $target = $targets[$accountId] ?? null;
            if ($target !== null && !self::isSynced($target, $releaseTag)) {
                $remaining[] = $target;
            }
        }

        return $remaining;
    }

    public static function generateUuidV7(): string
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
