<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Quotas;

use Flex\Kernel\Database\ScopedDatabasePort;
use Flex\Kernel\Entitlements\LocalEntityCapPort;
use Flex\Kernel\Entitlements\PreparedEntityCap;
use Flex\Kernel\Entitlements\TariffGatePort;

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
