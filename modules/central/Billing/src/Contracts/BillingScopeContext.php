<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Contracts;

use FlexCrm\Modules\Billing\Domain\BillingScope;

interface BillingScopeContext
{
    public function current(): BillingScope;
}
