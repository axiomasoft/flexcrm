<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Quotas;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\PreparedEntityCap;
use FlexChassis\Kernel\Entitlements\TariffGatePort;

final readonly class LocalEntityCapLimiter implements LocalEntityCapPort
{
    public function __construct(
        private ScopedDatabasePort $database,
        private TariffGatePort $tariffs,
    ) {}

    public function prepare(string $accountId, string $operation, string $metricKey, int $minimumEpoch = 1): PreparedEntityCap
    {
        return LocalEntityCapGuard::prepare($this->database, $this->tariffs, $accountId, $operation, $metricKey, $minimumEpoch);
    }
}
