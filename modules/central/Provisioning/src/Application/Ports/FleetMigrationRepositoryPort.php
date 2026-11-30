<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

interface FleetMigrationRepositoryPort
{
    /** @return array<string, mixed>|null */
    public function fetchMigration(object $controlConnection, string $releaseTag): ?array;

    /** @param array<string, mixed> $stats */
    public function insertMigration(
        object $controlConnection,
        string $id,
        string $releaseTag,
        string $phase,
        int $templateVersion,
        string $targetSchemaDigestHex,
        int $concurrency,
        int $iopsBudget,
        int $lockTimeoutMs,
        array $stats,
    ): void;

    /** @param array<string, mixed> $migration */
    public function claim(object $controlConnection, array $migration): ?string;

    public function releaseClaim(object $controlConnection, string $migrationId, string $claim): void;

    /** @param array<string, mixed> $stats */
    public function updateMigrationStatus(
        object $controlConnection,
        string $migrationId,
        string $status,
        array $stats,
        ?string $completedAt = null,
        string $claim = '',
    ): void;

    /** @return list<array<string, mixed>> */
    public function loadEligibleAccounts(object $controlConnection): array;

    /** @return array<string, mixed>|null */
    public function loadAccount(object $controlConnection, string $accountId): ?array;

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $migration
     */
    public function ensureSchemaStateRow(object $controlConnection, array $target, array $migration): void;

    public function incrementLockTimeoutRetry(object $controlConnection, string $accountId): void;

    public function markTargetFailed(object $controlConnection, string $accountId, string $migrationId): void;

    /** @param array<string, mixed> $target */
    public function recordTargetResult(
        object $controlConnection,
        array $target,
        int $templateVersion,
        string $releaseTag,
        string $incarnation,
        string $digestHex,
        bool $driftDetected,
        string $migrationId,
        string $status,
    ): bool;
}
