<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Contracts;

use Closure;

interface BillingOperationPort
{
    /** Run a vendor operation at transaction level zero. The callback performs database work only. */
    public function execute(object $operation, Closure $transactionalWork): mixed;
}
