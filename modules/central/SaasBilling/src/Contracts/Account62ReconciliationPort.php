<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

use FlexCrm\Modules\SaasBilling\Domain\BillingScope;

interface Account62ReconciliationPort
{
    public function record(BillingScope $scope, string $start, string $end, int $watermark, array $result): string;

    public function latest(BillingScope $scope, string $start, string $end): ?array;
}
