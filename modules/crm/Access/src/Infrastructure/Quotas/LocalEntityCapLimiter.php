<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Quotas;

use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCMS\Kernel\Entitlements\LocalEntityCapPort;
use FlexCMS\Kernel\Entitlements\PreparedEntityCap;
use FlexCMS\Kernel\Entitlements\TariffGatePort;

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
