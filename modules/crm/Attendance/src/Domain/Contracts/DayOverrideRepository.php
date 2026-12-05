<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;

/**
 * Pure role contract for `attendance.day_overrides`.
 */
interface DayOverrideRepository
{
    /**
     * @return list<DayOverride>
     */
    #[\NoDiscard]
    public function listForEmployeeInRange(
        string $companyId,
        string $employeeMemberId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array;

    /**
     * Company-scoped day overrides in the range. One read for the T-13 page.
     *
     * @return list<DayOverride>
     */
    #[\NoDiscard]
    public function listForCompanyInRange(
        string $companyId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array;

    #[\NoDiscard]
    public function upsert(DayOverride $override): DayOverride;
}
