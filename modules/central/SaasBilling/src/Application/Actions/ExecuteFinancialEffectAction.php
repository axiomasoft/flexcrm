<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application\Actions;

use Closure;
use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;

final readonly class ExecuteFinancialEffectAction
{
    public function __construct(private VerifyAdmissionTokenHandler $admission) {}

    /** Invoke a previously persisted provider intent at Tx0. */
    public function execute(BillingScope $scope, string $mode, Closure $driver): mixed
    {
        $this->admission->handle($scope, $mode);

        return $driver();
    }
}
