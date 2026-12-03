<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application;

use Closure;
use FlexCrm\Modules\Billing\Contracts\BillingOperationPort;

final readonly class ExecuteBillingOperationHandler
{
    public function __construct(private BillingOperationPort $operations) {}

    public function handle(object $operation, Closure $transactionalWork): mixed
    {
        return $this->operations->execute($operation, $transactionalWork);
    }
}
