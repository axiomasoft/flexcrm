<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\MemberKpiReport;

/**
 * Pure role contract for aggregating member task KPIs strictly in integer seconds.
 */
interface KpiCalculator
{
    #[\NoDiscard]
    public function computeForMember(
        string $companyId,
        string $memberId,
        string $fromDate,
        string $throughDate,
    ): MemberKpiReport;
}
