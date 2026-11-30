<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTargetPort;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use RuntimeException;

final readonly class RunClaimedFleetTargetAction
{
    public function __construct(
        private FleetMigrationRepositoryPort $repository,
        private TenantMigrationTargetPort $targets,
    ) {}

    /** @param array<string, mixed> $target @return array{synced: bool, drift_detected: bool, lock_exhausted: bool} */
    public function __invoke(
        object $controlConnection,
        string $releaseTag,
        string $claim,
        array $target,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        string $migratorRole,
    ): array {
        return $this->execute($controlConnection, $releaseTag, $claim, $target, $directConnector, $migrator, $digestHexCalculator, $migratorRole);
    }

    /** @param array<string, mixed> $target @return array{synced: bool, drift_detected: bool, lock_exhausted: bool} */
    public function execute(
        object $controlConnection,
        string $releaseTag,
        string $claim,
        array $target,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        string $migratorRole,
    ): array {
        $migration = $this->repository->fetchMigration($controlConnection, $releaseTag);
        if ($migration === null || ($migration['claim'] ?? null) !== $claim
            || !in_array($migration['status'], FleetMigrationWave::WAVE_STATUSES, true)
            || !in_array($target['account_id'], $migration['stats']['waves'][$migration['status']]['accounts'] ?? [], true)) {
            throw new RuntimeException('Fleet worker lost its wave claim.');
        }

        return $this->targets->migrateTarget(
            $controlConnection,
            $migration,
            $target,
            $directConnector,
            $migrator,
            $digestHexCalculator,
            ['migrator_role' => $migratorRole, 'max_lock_retries' => 3],
        );
    }
}
