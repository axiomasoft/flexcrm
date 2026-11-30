<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTargetPort;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use InvalidArgumentException;
use RuntimeException;

final readonly class MigrateDormantAccountJitAction
{
    public function __construct(
        private FleetMigrationRepositoryPort $repository,
        private TenantMigrationTargetPort $targets,
    ) {}

    /** @return array{account_id: string, status: string, http_status: int, retry_after?: int, migrated: bool} */
    public function __invoke(
        object $controlConnection,
        string $accountId,
        string $releaseTag,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        int $budgetSeconds = FleetMigrationWave::DORMANT_JIT_BUDGET_SECONDS,
        ?callable $monotonicClockSeconds = null,
        string $migratorRole = 'crm_core_migrator',
    ): array {
        return $this->execute(
            $controlConnection, $accountId, $releaseTag, $directConnector, $migrator,
            $digestHexCalculator, $budgetSeconds, $monotonicClockSeconds, $migratorRole,
        );
    }

    /** @return array{account_id: string, status: string, http_status: int, retry_after?: int, migrated: bool} */
    public function execute(
        object $controlConnection,
        string $accountId,
        string $releaseTag,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        int $budgetSeconds = FleetMigrationWave::DORMANT_JIT_BUDGET_SECONDS,
        ?callable $monotonicClockSeconds = null,
        string $migratorRole = 'crm_core_migrator',
    ): array {
        if ($budgetSeconds < 1 || $budgetSeconds > FleetMigrationWave::DORMANT_JIT_BUDGET_SECONDS) {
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

        $migration = $this->repository->fetchMigration($controlConnection, $releaseTag)
            ?? throw new RuntimeException("Unknown fleet migration release tag: {$releaseTag}");
        if (!in_array($migration['status'], FleetMigrationWave::ACTIVE_JIT_STATUSES, true)) {
            return $retry;
        }

        $target = $this->repository->loadAccount($controlConnection, $accountId);
        if ($target === null || $target['route_state'] !== 'active') {
            return $retry;
        }
        $synced = ['account_id' => $accountId, 'status' => 'synced', 'http_status' => 200];
        if (FleetMigrationWave::isSynced($target, $releaseTag)) {
            return $synced + ['migrated' => false];
        }
        if ($target['state_status'] !== 'dormant_behind') {
            return $retry;
        }

        $outcome = $this->targets->migrateTarget(
            $controlConnection,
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
}
