<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain;

use DateTimeImmutable;

/**
 * Pure domain SLO policy for fleet rollout auto-pause and IOPS concurrency throttling.
 */
final class FleetSloPolicy
{
    public const float MAX_ERROR_RATE = 0.01;
    public const float MAX_LOCK_TIMEOUT_RATE = 0.05;
    public const float MAX_P99_INCREASE_PCT = 30.0;
    public const float MAX_STANDBY_LAG_SECONDS = 2.0;

    /**
     * @param  array<string, mixed>  $health
     * @param  array<string, mixed>  $stats
     */
    public static function detectBreach(array $health, array $stats): ?string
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

    /** @param array<string, mixed> $health */
    public static function isIopsThrottled(array $health, int $iopsBudgetPct): bool
    {
        return (float) ($health['iops_pct'] ?? 0.0) > $iopsBudgetPct;
    }

    public static function effectiveConcurrency(bool $throttled, bool $hasDispatcher, int $maxConcurrencyCell): int
    {
        return $throttled || !$hasDispatcher ? 1 : max(1, min(16, $maxConcurrencyCell));
    }

    /**
     * @param  array<string, mixed>  $migration
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    public static function buildPauseResult(
        array $migration,
        string $reason,
        array $telemetry,
        DateTimeImmutable $now,
        array &$stats,
    ): array {
        $stats['paused_from_status'] = $migration['status'];
        $stats['pause_reason'] = $reason;
        $stats['paused_at'] = $now->format(DATE_ATOM);
        $stats['last_health'] = $telemetry;

        return [
            'release_tag' => $migration['release_tag'],
            'status' => 'paused',
            'halted' => true,
            'pause_reason' => $reason,
            'processed' => (int) ($stats['total_processed'] ?? 0),
            'synced' => (int) ($stats['total_synced'] ?? 0),
            'failed' => (int) ($stats['total_failed'] ?? 0),
            'drift_detected' => (int) ($stats['total_drift_detected'] ?? 0),
            'effective_concurrency' => 0,
            'stats' => $stats,
        ];
    }
}
