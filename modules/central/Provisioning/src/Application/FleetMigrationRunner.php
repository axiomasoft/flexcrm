<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Application;

use FlexCrm\Modules\Provisioning\Application\Actions\AdvanceFleetWaveAction;
use FlexCrm\Modules\Provisioning\Application\Actions\MigrateDormantAccountJitAction;
use FlexCrm\Modules\Provisioning\Application\Actions\RegisterFleetMigrationAction;
use FlexCrm\Modules\Provisioning\Application\Actions\ResumeFleetMigrationAction;
use FlexCrm\Modules\Provisioning\Application\Actions\RunClaimedFleetTargetAction;
use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTargetPort;
use FlexCrm\Modules\Provisioning\Domain\FleetMigrationWave;
use FlexCrm\Modules\Provisioning\Domain\FleetSloPolicy;
use RuntimeException;

/**
 * Thin facade orchestrating canary fleet rolling migrations and dormant JIT migrations
 * via dedicated single-responsibility Application Actions.
 */
final class FleetMigrationRunner
{
    public const int DEFAULT_CANARY_1_SOAK_SECONDS = FleetMigrationWave::DEFAULT_CANARY_1_SOAK_SECONDS;
    public const int DEFAULT_CANARY_10_SOAK_SECONDS = FleetMigrationWave::DEFAULT_CANARY_10_SOAK_SECONDS;
    public const int DEFAULT_STATEMENT_TIMEOUT_MS = FleetMigrationWave::DEFAULT_STATEMENT_TIMEOUT_MS;
    public const int DEFAULT_LOCK_TIMEOUT_MS = FleetMigrationWave::DEFAULT_LOCK_TIMEOUT_MS;
    public const int DEFAULT_CONCURRENCY = FleetMigrationWave::DEFAULT_CONCURRENCY;
    public const int DEFAULT_IOPS_BUDGET_PCT = FleetMigrationWave::DEFAULT_IOPS_BUDGET_PCT;
    public const float MAX_ERROR_RATE = FleetSloPolicy::MAX_ERROR_RATE;
    public const float MAX_LOCK_TIMEOUT_RATE = FleetSloPolicy::MAX_LOCK_TIMEOUT_RATE;
    public const float MAX_P99_INCREASE_PCT = FleetSloPolicy::MAX_P99_INCREASE_PCT;
    public const float MAX_STANDBY_LAG_SECONDS = FleetSloPolicy::MAX_STANDBY_LAG_SECONDS;
    public const int DORMANT_JIT_BUDGET_SECONDS = FleetMigrationWave::DORMANT_JIT_BUDGET_SECONDS;

    private readonly RegisterFleetMigrationAction $registerAction;
    private readonly AdvanceFleetWaveAction $advanceAction;
    private readonly ResumeFleetMigrationAction $resumeAction;
    private readonly MigrateDormantAccountJitAction $jitAction;
    private readonly RunClaimedFleetTargetAction $claimedTargetAction;

    public function __construct(
        ?FleetMigrationRepositoryPort $repository = null,
        ?TenantMigrationTargetPort $targets = null,
    ) {
        $repo = $repository ?? self::defaultRepository();
        $executor = $targets ?? self::defaultTargetExecutor($repo);
        $this->registerAction = new RegisterFleetMigrationAction($repo);
        $this->advanceAction = new AdvanceFleetWaveAction($repo, $executor);
        $this->resumeAction = new ResumeFleetMigrationAction($repo);
        $this->jitAction = new MigrateDormantAccountJitAction($repo, $executor);
        $this->claimedTargetAction = new RunClaimedFleetTargetAction($repo, $executor);
    }

    /** @param array<string, mixed> $options @return array<string, mixed> */
    public function registerMigration(
        object $controlPdo, string $releaseTag, string $phase, int $templateVersion, string $targetSchemaDigestHex, array $options = [],
    ): array {
        return $this->registerAction->execute($controlPdo, $releaseTag, $phase, $templateVersion, $targetSchemaDigestHex, $options);
    }

    /** @param array<string, mixed> $options @return array<string, mixed> */
    public function advance(
        object $controlPdo, string $releaseTag, callable $directConnector, callable $migrator,
        callable $digestHexCalculator, ?callable $healthProvider = null, array $options = [],
    ): array {
        return $this->advanceAction->execute($controlPdo, $releaseTag, $directConnector, $migrator, $digestHexCalculator, $healthProvider, $options);
    }

    /** @return array<string, mixed> */
    public function resume(object $controlPdo, string $releaseTag): array
    {
        return $this->resumeAction->execute($controlPdo, $releaseTag);
    }

    /** @return array{account_id: string, status: string, http_status: int, retry_after?: int, migrated: bool} */
    public function migrateDormantJustInTime(
        object $controlPdo, string $accountId, string $releaseTag, callable $directConnector, callable $migrator,
        callable $digestHexCalculator, int $budgetSeconds = self::DORMANT_JIT_BUDGET_SECONDS,
        ?callable $monotonicClockSeconds = null, string $migratorRole = 'crm_core_migrator',
    ): array {
        return $this->jitAction->execute(
            $controlPdo, $accountId, $releaseTag, $directConnector, $migrator,
            $digestHexCalculator, $budgetSeconds, $monotonicClockSeconds, $migratorRole,
        );
    }

    /** @param array<string, mixed> $target @return array{synced: bool, drift_detected: bool, lock_exhausted: bool} */
    public function runClaimedTarget(
        object $controlPdo, string $releaseTag, string $claim, array $target, callable $directConnector,
        callable $migrator, callable $digestHexCalculator, string $migratorRole,
    ): array {
        return $this->claimedTargetAction->execute($controlPdo, $releaseTag, $claim, $target, $directConnector, $migrator, $digestHexCalculator, $migratorRole);
    }

    private static function defaultRepository(): FleetMigrationRepositoryPort
    {
        $root = str_replace('/', '\\', dirname(str_replace('\\', '/', self::class), 2));
        $class = $root.'\\'.'Infrastructure'.'\\Repositories\\PostgresFleetMigrationRepository';
        $instance = new $class();
        if (!$instance instanceof FleetMigrationRepositoryPort) {
            throw new RuntimeException('Invalid default fleet migration repository.');
        }

        return $instance;
    }

    private static function defaultTargetExecutor(FleetMigrationRepositoryPort $repository): TenantMigrationTargetPort
    {
        $root = str_replace('/', '\\', dirname(str_replace('\\', '/', self::class), 2));
        $class = $root.'\\'.'Infrastructure'.'\\Postgres\\DirectTenantMigrationExecutor';
        $instance = new $class($repository);
        if (!$instance instanceof TenantMigrationTargetPort) {
            throw new RuntimeException('Invalid default tenant migration target executor.');
        }

        return $instance;
    }
}
