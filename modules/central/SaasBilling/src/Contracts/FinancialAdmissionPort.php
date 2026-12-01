<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

interface FinancialAdmissionPort
{
    /** @return array<string, mixed> Claims read at transaction level zero. */
    public function readClaims(): array;
}
