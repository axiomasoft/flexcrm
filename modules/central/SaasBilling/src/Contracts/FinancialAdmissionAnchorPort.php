<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Contracts;

interface FinancialAdmissionAnchorPort
{
    /** @return array<string, mixed> The current adopted session, or an empty result if unavailable. */
    public function current(BillingScopeReference $scope): array;
}
