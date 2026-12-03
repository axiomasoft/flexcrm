<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Contracts;

use FlexCrm\Modules\Billing\Domain\BillingScope;

interface Account62ReconciliationPort
{
    public function record(BillingScope $scope, string $start, string $end, int $watermark, array $result): string;

    public function latest(BillingScope $scope, string $start, string $end): ?array;
}
