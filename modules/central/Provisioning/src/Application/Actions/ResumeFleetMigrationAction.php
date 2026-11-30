<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use RuntimeException;

final readonly class ResumeFleetMigrationAction
{
    public function __construct(private FleetMigrationRepositoryPort $repository) {}

    /** @return array{release_tag: string, status: string} */
    public function __invoke(object $controlConnection, string $releaseTag): array
    {
        return $this->execute($controlConnection, $releaseTag);
    }

    /** @return array{release_tag: string, status: string} */
    public function execute(object $controlConnection, string $releaseTag): array
    {
        $migration = $this->repository->fetchMigration($controlConnection, $releaseTag);
        if ($migration === null || $migration['status'] !== 'paused') {
            throw new RuntimeException("Fleet migration {$releaseTag} is not paused.");
        }
        $stats = $migration['stats'];
        $resumeTo = (string) ($stats['paused_from_status'] ?? 'pending');
        if (!in_array($resumeTo, ['pending', 'canary_1', 'canary_10', 'rolling_100'], true)) {
            $resumeTo = 'pending';
        }
        $claim = $this->repository->claim($controlConnection, $migration)
            ?? throw new RuntimeException("Fleet migration {$releaseTag} is already being updated.");
        try {
            unset($stats['pause_reason'], $stats['health_window'], $stats['error_rate'], $stats['lock_timeout_rate']);
            $this->repository->updateMigrationStatus($controlConnection, $migration['id'], $resumeTo, $stats, claim: $claim);
        } finally {
            $this->repository->releaseClaim($controlConnection, $migration['id'], $claim);
        }

        return ['release_tag' => $releaseTag, 'status' => $resumeTo];
    }
}
