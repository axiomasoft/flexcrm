<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\StorageGauge\Services;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGaugeRepository;

final readonly class StorageGaugeReporter
{
    public function __construct(private StorageGaugeRepository $gauges) {}

    /** @return array{storage.active_bytes:string, storage.legal_hold_bytes:string} */
    public function sample(ScopeContext $scope): array
    {
        return $this->gauges->sample($scope)->series();
    }
}
