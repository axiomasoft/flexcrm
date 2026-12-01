<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use FlexCrm\Modules\SaasBilling\Application\Actions\VerifyAdmissionTokenAction;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;

final readonly class VerifyAdmissionTokenHandler
{
    public function __construct(private VerifyAdmissionTokenAction $action) {}

    public function handle(BillingScope $scope, string $mode): array
    {
        return $this->action->execute($scope, $mode);
    }
}
