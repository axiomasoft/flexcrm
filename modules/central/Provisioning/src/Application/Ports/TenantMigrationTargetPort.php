<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application\Ports;

interface TenantMigrationTargetPort
{
    /**
     * @param  array<string, mixed>  $migration
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $options
     * @return array{synced: bool, drift_detected: bool, lock_exhausted: bool}
     */
    public function migrateTarget(
        object $controlConnection,
        array $migration,
        array $target,
        callable $directConnector,
        callable $migrator,
        callable $digestHexCalculator,
        array $options,
    ): array;
}
