<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTargetPort;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use FlexCrm\Modules\Provisioning\Domain\FleetSloPolicy;
use RuntimeException;

final readonly class AdvanceFleetWaveAction
{
    public function __construct(
        private FleetMigrationRepositoryPort $repository,
        private TenantMigrationTargetPort $targets,
    ) {}

    /** @param array<string, mixed> $options @return array<string, mixed> */
    public function __invoke(
        object $controlConnection, string $releaseTag, callable $directConnector, callable $migrator,
        callable $digestHexCalculator, ?callable $healthProvider = null, array $options = [],
    ): array {
        return $this->execute($controlConnection, $releaseTag, $directConnector, $migrator, $digestHexCalculator, $healthProvider, $options);
    }

    /** @param array<string, mixed> $options @return array<string, mixed> */
    public function execute(
        object $controlConnection, string $releaseTag, callable $directConnector, callable $migrator,
        callable $digestHexCalculator, ?callable $healthProvider = null, array $options = [],
    ): array {
        $migration = $this->repository->fetchMigration($controlConnection, $releaseTag)
            ?? throw new RuntimeException("Unknown fleet migration release tag: {$releaseTag}");
        $status = $migration['status'];
        $idle = FleetMigrationWave::idleResult($releaseTag, $status, $migration['stats']);
        if (in_array($status, ['paused', 'aborted', 'completed'], true)) {
            return $idle;
        }
        $claim = $this->repository->claim($controlConnection, $migration);
        if ($claim === null) {
            return $idle + ['busy' => true];
        }

        $safeToRelease = true;
        try {
            $migration = $this->repository->fetchMigration($controlConnection, $releaseTag);
            $status = $migration['status'];
            $stats = $migration['stats'];
            $now = $options['now'] ?? new DateTimeImmutable();
            $health = $healthProvider ?? static fn (): array => [];
            $observation = $health($status, $stats);
            if (($breach = FleetSloPolicy::detectBreach($observation, $stats)) !== null) {
                return $this->pause($controlConnection, $migration, $breach, $observation, $now, $stats, $claim);
            }

            $wave = FleetMigrationWave::resolveNextWave(
                $status, $stats, $now,
                $options['canary_1_soak_seconds'] ?? FleetMigrationWave::DEFAULT_CANARY_1_SOAK_SECONDS,
                $options['canary_10_soak_seconds'] ?? FleetMigrationWave::DEFAULT_CANARY_10_SOAK_SECONDS,
            );
            if ($wave === null) {
                return array_replace($idle, ['status' => $status, 'stats' => $stats, 'waiting_soak' => true, 'halted' => false]);
            }

            $remaining = FleetMigrationWave::selectWaveTargets($this->repository->loadEligibleAccounts($controlConnection), $wave, $releaseTag, $now, $stats);
            $migration['status'] = $wave;
            $this->repository->updateMigrationStatus($controlConnection, $migration['id'], $wave, $stats, claim: $claim);
            $summary = ['processed' => 0, 'synced' => 0, 'failed' => 0, 'drift_detected' => 0, 'lock_exhausted' => 0];
            $failedThisTick = false;
            $dispatch = $options['dispatch'] ?? null;

            do {
                $observation = $health($wave, $stats);
                if (($breach = FleetSloPolicy::detectBreach($observation, $stats)) !== null) {
                    return array_replace($this->pause($controlConnection, $migration, $breach, $observation, $options['now'] ?? new DateTimeImmutable(), $stats, $claim), $summary);
                }

                $throttled = FleetSloPolicy::isIopsThrottled($observation, (int) $migration['iops_budget_pct']);
                $concurrency = FleetSloPolicy::effectiveConcurrency($throttled, $dispatch !== null, (int) $migration['max_concurrency_cell']);
                $stats['effective_concurrency'] = $concurrency;
                $stats['iops_throttled'] = $throttled;
                if ($remaining === []) {
                    break;
                }

                $batch = array_splice($remaining, 0, $concurrency);
                $this->repository->updateMigrationStatus($controlConnection, $migration['id'], $wave, $stats, claim: $claim);
                if ($dispatch === null) {
                    $outcomes = [$this->targets->migrateTarget($controlConnection, $migration, $batch[0], $directConnector, $migrator, $digestHexCalculator, $options)];
                } else {
                    // A failed dispatcher may still have workers running. Let the claim expire in that case.
                    $safeToRelease = false;
                    $outcomes = $dispatch($batch, $claim);
                    $safeToRelease = true;
                }
                if (count($outcomes) !== count($batch)) {
                    throw new RuntimeException('Fleet dispatcher returned an incomplete batch.');
                }
                $failedThisTick = FleetMigrationWave::recordBatchOutcomes($stats, $summary, $wave, $outcomes) || $failedThisTick;
                $this->repository->updateMigrationStatus($controlConnection, $migration['id'], $wave, $stats, claim: $claim);
            } while (true);

            [$finalStatus, $completedAt] = $this->finalizeWave($controlConnection, $wave, $releaseTag, $failedThisTick, $options, $stats);
            $this->repository->updateMigrationStatus($controlConnection, $migration['id'], $finalStatus, $stats, $completedAt, $claim);

            return $summary + [
                'release_tag' => $releaseTag, 'status' => $finalStatus, 'halted' => false,
                'waiting_soak' => false, 'effective_concurrency' => $concurrency, 'stats' => $stats,
            ];
        } finally {
            if ($safeToRelease) {
                $this->repository->releaseClaim($controlConnection, $migration['id'], $claim);
            }
        }
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $stats @return array{string, ?string} */
    private function finalizeWave(object $controlConnection, string $wave, string $releaseTag, bool $failed, array $options, array &$stats): array
    {
        if ($failed) {
            return [$wave, null];
        }
        $finishedAt = ($options['now'] ?? new DateTimeImmutable())->format(DATE_ATOM);
        $stats['waves'][$wave]['completed_at'] = $finishedAt;
        if ($wave !== 'rolling_100') {
            return [$wave, null];
        }
        $unsynced = array_filter($this->repository->loadEligibleAccounts($controlConnection), static fn (array $t): bool => !FleetMigrationWave::isSynced($t, $releaseTag));
        if ($unsynced === []) {
            return ['completed', $finishedAt];
        }
        unset($stats['waves'][$wave]['completed_at']);
        $stats['waves'][$wave]['accounts'] = array_column($unsynced, 'account_id');

        return [$wave, null];
    }

    /** @param array<string, mixed> $migration @param array<string, mixed> $telemetry @param array<string, mixed> $stats @return array<string, mixed> */
    private function pause(object $controlConnection, array $migration, string $reason, array $telemetry, DateTimeImmutable $now, array $stats, string $claim): array
    {
        $result = FleetSloPolicy::buildPauseResult($migration, $reason, $telemetry, $now, $stats);
        $this->repository->updateMigrationStatus($controlConnection, $migration['id'], 'paused', $stats, claim: $claim);

        return $result;
    }
}
