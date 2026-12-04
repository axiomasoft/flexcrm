<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use FlexCrm\Modules\Attendance\Domain\Entities\WorkSchedule;

/**
 * Pure role contract for `attendance.work_schedules`.
 */
interface WorkScheduleRepository
{
    /**
     * @return list<WorkSchedule>
     */
    #[\NoDiscard]
    public function listByCompany(string $companyId): array;

    #[\NoDiscard]
    public function findById(string $companyId, string $scheduleId): ?WorkSchedule;
}
