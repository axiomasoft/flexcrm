<?php

declare(strict_types=1);

namespace FlexCrm\Box\ControlPlane;

/**
 * Local license and quota configuration for ModularBox deployments (replaces the cloud central cell).
 */
final readonly class BoxLicenseConfig
{
    /**
     * @param  list<string>  $enabledModules
     */
    public function __construct(
        public string $accountId,
        public string $planCode,
        public array $enabledModules,
        public int $maxSeats,
        public int $maxStorageBytes,
        public int $aiTokenBudgetMonthly,
        public string $expiresAtIso,
    ) {}
}
