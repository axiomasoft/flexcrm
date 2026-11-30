<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Actions;

use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use RuntimeException;

final readonly class RegisterFleetMigrationAction
{
    public function __construct(private FleetMigrationRepositoryPort $repository) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function __invoke(
        object $controlConnection,
        string $releaseTag,
        string $phase,
        int $templateVersion,
        string $targetSchemaDigestHex,
        array $options = [],
    ): array {
        return $this->execute($controlConnection, $releaseTag, $phase, $templateVersion, $targetSchemaDigestHex, $options);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function execute(
        object $controlConnection,
        string $releaseTag,
        string $phase,
        int $templateVersion,
        string $targetSchemaDigestHex,
        array $options = [],
    ): array {
        $concurrency = (int) ($options['max_concurrency_cell'] ?? FleetMigrationWave::DEFAULT_CONCURRENCY);
        $iopsBudget = (int) ($options['iops_budget_pct'] ?? FleetMigrationWave::DEFAULT_IOPS_BUDGET_PCT);
        $lockTimeoutMs = (int) ($options['lock_timeout_ms'] ?? FleetMigrationWave::DEFAULT_LOCK_TIMEOUT_MS);

        FleetMigrationWave::validateRegistration(
            $releaseTag,
            $phase,
            $templateVersion,
            $targetSchemaDigestHex,
            $concurrency,
            $iopsBudget,
            $lockTimeoutMs,
        );

        $existing = $this->repository->fetchMigration($controlConnection, $releaseTag);
        if ($existing !== null) {
            if (!hash_equals($existing['target_digest_hex'], $targetSchemaDigestHex)
                || (int) $existing['template_version'] !== $templateVersion
                || $existing['phase'] !== $phase) {
                throw new RuntimeException("Fleet migration {$releaseTag} already exists with a different target digest or template version.");
            }

            return $existing;
        }

        $id = $options['id'] ?? FleetMigrationWave::generateUuidV7();
        $stats = $options['stats_json'] ?? [];
        unset($stats['_claim'], $stats['_claim_until']);

        $this->repository->insertMigration(
            $controlConnection,
            $id,
            $releaseTag,
            $phase,
            $templateVersion,
            $targetSchemaDigestHex,
            $concurrency,
            $iopsBudget,
            $lockTimeoutMs,
            $stats,
        );

        $created = $this->repository->fetchMigration($controlConnection, $releaseTag);
        if ($created === null || !hash_equals($created['target_digest_hex'], $targetSchemaDigestHex)
            || (int) $created['template_version'] !== $templateVersion || $created['phase'] !== $phase) {
            throw new RuntimeException("Failed to load registered fleet migration {$releaseTag}.");
        }

        return $created;
    }
}
