<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\StorageGauge;

use FlexChassis\Kernel\Scope\ScopeContext;

interface StorageGaugeRepository
{
    public function sample(ScopeContext $scope): StorageGauge;
}
